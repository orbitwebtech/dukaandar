<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit M4 (user decisions 2026-11-27): deleting an order SOFT-deletes it (orders.deleted_at, migration 000042).
 *  - The order and its lines stay in the database, hidden everywhere: order list and pages (not found), invoice PDF and
 *    the public invoice link (not found), dashboard, reports and exports, the customer page and stats, the product page's
 *    order history, and the stock history (its rows lose the order link and keep the number, as before).
 *  - The delete does what it always did: a delivered order's stock comes back, its coupon is released, the customer's
 *    stats are recounted.
 *  - An order number is never given again, also after the newest order is deleted and also for a duplicated order.
 *  - No restore; who may delete (orders.delete) and which orders can be deleted are unchanged.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class OrderSoftDeleteTest extends TestCase
{
    use StockLedgerFixtures;

    private const SHARED_PROPS = ['errors', 'auth', 'flash'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function props(TestResponse $response): array
    {
        $props = json_decode(json_encode($response->viewData('page')), true)['props'];

        return array_diff_key($props, array_flip(self::SHARED_PROPS));
    }

    private function deleteOrder(Order $order): TestResponse
    {
        return $this->delete("{$this->s()}/orders/{$order->id}");
    }

    private function rows(string $table, string $column, int $id): array
    {
        return DB::table($table)->where($column, $id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['orders', 'order_items', 'products', 'product_variants', 'stock_movements', 'customers', 'coupons', 'coupon_issuances'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return $out;
    }

    /** Everything the dashboard, the reports and the report exports show for this store. */
    private function dashboardReportsAndExports(): array
    {
        $out = [
            'dashboard' => $this->props($this->get("{$this->s()}/dashboard")->assertOk()),
            'inventory' => $this->props($this->get("{$this->s()}/reports/inventory")->assertOk()),
            'sales' => $this->props($this->get("{$this->s()}/reports/sales")->assertOk()),
            'sales-persons' => $this->props($this->get("{$this->s()}/reports/sales-persons")->assertOk()),
            'profit-loss' => $this->props($this->get("{$this->s()}/reports/profit-loss")->assertOk()),
        ];
        foreach (['sales', 'salespersons', 'margin', 'profit'] as $type) {
            $out["export-{$type}"] = $this->get("{$this->s()}/reports/export/{$type}")->assertOk()->streamedContent();
        }
        return $out;
    }

    private function member(array $permissions): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Member', 'email' => 'member' . count($permissions) . '@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => 'employee', 'permissions' => $permissions]);
        return $user;
    }

    // ------------------------------------------------------------------ the record is kept

    public function test_deleting_keeps_the_order_and_its_lines_but_the_order_is_gone_from_the_app(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)], ['status' => 'delivered', 'payment_status' => 'paid']);
        $orderRow = $this->rows('orders', 'id', $order->id)[0];
        $lines = $this->rows('order_items', 'order_id', $order->id);
        $this->assertNull($orderRow['deleted_at']);

        $this->deleteOrder($order)->assertRedirect("{$this->s()}/orders")->assertSessionHas('success', 'Order deleted.');

        $kept = $this->rows('orders', 'id', $order->id)[0];
        $this->assertNotNull($kept['deleted_at'], 'the order row stays, marked deleted');
        $this->assertSame(array_diff_key($orderRow, array_flip(['deleted_at', 'updated_at'])), array_diff_key($kept, array_flip(['deleted_at', 'updated_at'])),
            'number, customer, figures, status and payment kept as they were');
        $this->assertSame($lines, $this->rows('order_items', 'order_id', $order->id), 'every line kept, unchanged');
        $this->assertNull(Order::find($order->id), 'hidden from the app');
        $this->assertSame($order->order_number, Order::withTrashed()->find($order->id)->order_number);
    }

    public function test_a_deleted_order_cannot_be_opened_changed_duplicated_printed_or_deleted_again(): void
    {
        $other = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $publicInvoice = URL::signedRoute('public.invoice', ['order' => $order->id]);
        $this->get($publicInvoice)->assertOk();
        $this->deleteOrder($order)->assertSessionHas('success', 'Order deleted.');
        $before = $this->snapshot();

        $base = "{$this->s()}/orders/{$order->id}";
        $this->get($base)->assertNotFound();
        $this->get("{$base}/edit")->assertNotFound();
        $this->put($base, $this->orderPayload([$this->line($this->shirt, 1)], ['status' => 'confirmed']))->assertNotFound();
        $this->patch("{$base}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertNotFound();
        $this->post("{$base}/duplicate")->assertNotFound();
        $this->post("{$base}/send-invoice")->assertNotFound();
        $this->get("{$base}/invoice-pdf")->assertNotFound();
        $this->get($publicInvoice)->assertNotFound();
        $this->deleteOrder($order)->assertNotFound();
        $this->assertSame($before, $this->snapshot(), 'nothing changed by any of these');

        // the order list shows only the other order, also when searching for the deleted order's number
        $this->assertSame([$other->id], array_column($this->props($this->get("{$this->s()}/orders")->assertOk())['orders']['data'], 'id'));
        $this->assertSame([], $this->props($this->get("{$this->s()}/orders?search={$order->order_number}")->assertOk())['orders']['data']);
    }

    // ------------------------------------------------------------------ what a delete does is unchanged

    public function test_deleting_still_restores_stock_releases_the_coupon_and_recounts_the_customer(): void
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Ten off', 'code' => 'PCT10', 'discount_type' => 'percent',
            'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        $copy = CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $coupon->increment('times_issued');

        $kept = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'delivered', 'payment_status' => 'paid']);
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'delivered', 'payment_status' => 'paid',
            'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10]);
        $this->assertSame(47, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame([$order->id, 1], [$copy->fresh()->used_order_id, (int) $coupon->fresh()->times_redeemed]);
        $this->assertSame(2, (int) $this->customer->fresh()->total_orders);

        $this->deleteOrder($order)->assertSessionHas('success', 'Order deleted.');

        $this->assertSame(49, (int) $this->shirt->fresh()->stock_qty, 'the delivered order\'s 2 shirts are back');
        $this->assertSame([null, null, 0], [$copy->fresh()->used_order_id, $copy->fresh()->used_at, (int) $coupon->fresh()->times_redeemed], 'coupon released');
        $customer = $this->customer->fresh();
        $this->assertSame([1, (float) $kept->total, $kept->order_date->toDateString()],
            [(int) $customer->total_orders, (float) $customer->total_spent, substr((string) $customer->last_order_date, 0, 10)], 'stats without the deleted order');
        $this->assertSame(['PCT10', '19.90'], [Order::withTrashed()->find($order->id)->coupon_code, Order::withTrashed()->find($order->id)->discount_amount],
            'the kept record still shows its coupon and discount');

        // stock history: the deleted order's rows keep its number, without the order link (shown as "order deleted");
        // the other order's rows keep theirs
        $ledger = DB::table('stock_movements')->whereIn('reference_label', [$order->order_number, $kept->order_number])->orderBy('id')
            ->get(['type', 'quantity_change', 'order_id', 'reference_label'])->map(fn ($r) => (array) $r)->all();
        $this->assertSame([
            ['type' => 'sale', 'quantity_change' => -1, 'order_id' => $kept->id, 'reference_label' => $kept->order_number],
            ['type' => 'sale', 'quantity_change' => -2, 'order_id' => null, 'reference_label' => $order->order_number],
            ['type' => 'sale_reversal', 'quantity_change' => 2, 'order_id' => null, 'reference_label' => $order->order_number],
        ], $ledger);
        $history = $this->props($this->get("{$this->s()}/products/{$this->shirt->id}")->assertOk())['movements']['data'];
        $this->assertSame([[null, $order->order_number], [null, $order->order_number], [$kept->id, $kept->order_number]],
            array_map(fn ($m) => [$m['order_id'], $m['reference_label']], array_values(array_filter($history, fn ($m) => $m['reference_label'] !== null))));
    }

    // ------------------------------------------------------------------ hidden from lists, reports and history pages

    public function test_deleted_orders_are_left_out_of_the_dashboard_reports_and_exports(): void
    {
        $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'delivered', 'payment_status' => 'paid']);
        $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed', 'payment_status' => 'pending']);
        $withoutIt = $this->dashboardReportsAndExports();

        // another order: delivered (stock, margin, categories, top products, customers) with a variant line, and pending
        $order = $this->createOrder([$this->line($this->cap, 2), $this->line($this->saree, 1, $this->red)], ['status' => 'delivered', 'payment_status' => 'partial',
            'sales_user_id' => $this->owner->id]);
        $withIt = $this->dashboardReportsAndExports();
        foreach (['dashboard', 'inventory', 'sales', 'sales-persons', 'profit-loss', 'export-sales', 'export-salespersons', 'export-margin', 'export-profit'] as $page) {
            $this->assertNotEquals($withoutIt[$page], $withIt[$page], "precondition: {$page} counts the order while it exists");
        }

        $this->deleteOrder($order)->assertSessionHas('success', 'Order deleted.');

        $after = $this->dashboardReportsAndExports();
        foreach ($withoutIt as $page => $shown) {
            $this->assertEquals($shown, $after[$page], "{$page}: exactly as if the deleted order never existed");
        }
    }

    public function test_the_customer_page_and_the_product_order_history_leave_out_deleted_orders(): void
    {
        $kept = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'delivered', 'payment_status' => 'paid']);
        $order = $this->createOrder([$this->line($this->shirt, 3)], ['status' => 'confirmed']);
        $this->assertSame(2, $this->props($this->get("{$this->s()}/products/{$this->shirt->id}")->assertOk())['orderHistory']['total_orders']);

        $this->deleteOrder($order)->assertSessionHas('success', 'Order deleted.');

        $customer = $this->props($this->get("{$this->s()}/customers/{$this->customer->id}")->assertOk())['customer'];
        $this->assertSame([$kept->id], array_column($customer['orders'], 'id'));
        $history = $this->props($this->get("{$this->s()}/products/{$this->shirt->id}")->assertOk())['orderHistory'];
        $this->assertSame([1, [$kept->id]], [$history['total_orders'], array_column($history['orders'], 'id')]);
    }

    // ------------------------------------------------------------------ order numbers

    public function test_a_deleted_orders_number_is_never_given_again(): void
    {
        $a = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $b = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->assertSame(['ORD-0001', 'ORD-0002'], [$a->order_number, $b->order_number]);

        // the NEWEST order is deleted: its number is not given to the next order
        $this->deleteOrder($b)->assertSessionHas('success', 'Order deleted.');
        $this->assertSame('ORD-0003', $this->props($this->get("{$this->s()}/orders/create")->assertOk())['nextOrderNumber']);
        $c = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->assertSame('ORD-0003', $c->order_number);

        // every order deleted: numbering still continues
        $this->deleteOrder($c)->assertSessionHas('success', 'Order deleted.');
        $this->deleteOrder($a)->assertSessionHas('success', 'Order deleted.');
        $this->assertSame(0, Order::count());
        $d = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->assertSame('ORD-0004', $d->order_number);
        $this->assertSame(['ORD-0001', 'ORD-0002', 'ORD-0003', 'ORD-0004'], Order::withTrashed()->orderBy('id')->pluck('order_number')->all(), 'each number once');
    }

    public function test_duplicating_after_the_newest_order_was_deleted_takes_a_new_number(): void
    {
        $a = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $b = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->deleteOrder($b)->assertSessionHas('success', 'Order deleted.');

        $this->post("{$this->s()}/orders/{$a->id}/duplicate")->assertRedirect();

        $copy = Order::where('id', '>', $b->id)->sole();
        $this->assertSame('ORD-0003', $copy->order_number, 'not the deleted ORD-0002');
    }

    // ------------------------------------------------------------------ permissions unchanged

    public function test_deleting_still_needs_the_orders_delete_permission(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);

        $this->actingAs($this->member(['orders.read']));
        $this->deleteOrder($order)->assertForbidden();
        $this->assertNull(Order::withTrashed()->find($order->id)->deleted_at, 'not deleted');

        $this->actingAs($this->member(['orders.read', 'orders.delete']));
        $this->deleteOrder($order)->assertSessionHas('success', 'Order deleted.');
        $this->assertNotNull(Order::withTrashed()->find($order->id)->deleted_at);
    }

    // ------------------------------------------------------------------ the migration (in-memory database only)

    public function test_the_migration_adds_a_nullable_deleted_at_and_refuses_to_roll_back_over_deleted_orders(): void
    {
        $migration = require database_path('migrations/2024_01_01_000042_add_soft_deletes_to_orders.php');
        $this->assertTrue(Schema::hasColumn('orders', 'deleted_at'));
        $active = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->assertNull(DB::table('orders')->where('id', $active->id)->value('deleted_at'), 'orders are active by default');

        // rolling back would bring a deleted order back as an active one: refused, nothing changed
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->deleteOrder($order)->assertSessionHas('success', 'Order deleted.');
        try {
            $migration->down();
            $this->fail('the roll-back should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('soft-deleted', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('orders', 'deleted_at'));

        // with no deleted order it rolls back and re-applies cleanly
        DB::table('orders')->where('id', $order->id)->delete();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('orders', 'deleted_at'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('orders', 'deleted_at'));
        $this->assertSame([$active->id], Order::pluck('id')->all());
    }

    // ------------------------------------------------------------------ a consequence (approved): lines are kept

    public function test_a_product_sold_only_in_a_deleted_order_stays_archived_and_cannot_be_deleted_permanently(): void
    {
        $temp = $this->product(['name' => 'Temp Dupatta', 'sku' => 'TEMP-D', 'stock_qty' => 0]);
        $order = $this->createOrder([$this->line($temp, 1)], ['status' => 'cancelled']); // no stock needed, none moved
        $this->deleteOrder($order)->assertSessionHas('success', 'Order deleted.');
        $this->delete("{$this->s()}/products/{$temp->id}")->assertRedirect(); // archive

        $this->from("{$this->s()}/products/{$temp->id}")->delete("{$this->s()}/products/{$temp->id}/permanent")->assertRedirect()
            ->assertSessionHasErrors(['permanent_delete' => '"Temp Dupatta" can\'t be deleted permanently: it appears in 1 order. '
                . 'A product used in orders or purchases stays archived, so those records stay complete.']);

        $this->assertNotNull(DB::table('products')->where('id', $temp->id)->first(), 'kept: the deleted order\'s line still needs it');
        $this->assertSame(1, DB::table('order_items')->where('order_id', $order->id)->count());
    }
}
