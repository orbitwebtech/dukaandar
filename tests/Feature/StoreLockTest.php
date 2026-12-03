<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Store Lock A2 (approved 2026-12-03): the store row is no longer the lock of order numbers, SKUs and purchases that create
 * products. Each store has two dedicated lock rows in store_locks (migration 000046):
 *  - order_numbers: the first statement of an order create / duplicate (the number is read under it, as before);
 *  - catalog: the first lock of SKU changes (product create / edit / copy / import) and of a purchase that creates products.
 * A store gets its rows when it is created (Store created event); the migration adds them for the stores that existed. A
 * missing row is never created inside those transactions: the store row is locked instead (the lock used before A2) and a
 * warning is logged. Order numbers are generated as before (Order::generateOrderNumber; M4: never reused).
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class StoreLockTest extends TestCase
{
    use StockLedgerFixtures;

    private const ORDER_NUMBERS_LOCK = '/^select \* from "store_locks" where "store_id" = \? and "name" = \? limit 1 \[\d+,"order_numbers"\]$/';
    private const CATALOG_LOCK = '/^select \* from "store_locks" where "store_id" = \? and "name" = \? limit 1 \[\d+,"catalog"\]$/';
    private const STORE_ROW_LOCK = '/^select \* from "stores" where "stores"\."id" = \?/';
    private const NEXT_NUMBER = '/^select \* from "orders" where "store_id" = \? order by "id" desc limit 1/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    /** The statements (SQL + bindings) of the first transaction the action opens. */
    private function transactionOf(callable $action): array
    {
        $log = [];
        Event::listen(TransactionBeginning::class, function () use (&$log) { $log[] = 'BEGIN'; });
        Event::listen(TransactionCommitted::class, function () use (&$log) { $log[] = 'COMMIT'; });
        Event::listen(TransactionRolledBack::class, function () use (&$log) { $log[] = 'ROLLBACK'; });
        DB::listen(function (QueryExecuted $q) use (&$log) { $log[] = $q->sql . ' ' . json_encode($q->bindings); });
        $action();
        $start = array_search('BEGIN', $log, true);
        $this->assertNotFalse($start, 'the action runs in a transaction');
        $end = $start + 1;
        while (isset($log[$end]) && !in_array($log[$end], ['COMMIT', 'ROLLBACK'], true)) {
            $end++;
        }

        return array_values(array_slice($log, $start + 1, $end - $start - 1));
    }

    private function first(array $statements, string $pattern): int
    {
        foreach ($statements as $i => $sql) {
            if (preg_match($pattern, $sql)) {
                return $i;
            }
        }
        $this->fail("no statement matches {$pattern}\n" . implode("\n", $statements));
    }

    private function lockRows(int $storeId): array
    {
        return DB::table('store_locks')->where('store_id', $storeId)->orderBy('name')->pluck('name')->all();
    }

    private function newProductForm(array $over): array
    {
        return $over + ['barcode' => '', 'category_id' => null, 'description' => '', 'cost_price' => 10.5, 'tax_rate' => 0,
            'selling_price' => 20.5, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => []];
    }

    // ------------------------------------------------------------------ the lock rows

    public function test_every_store_has_its_two_lock_rows_from_the_moment_it_is_created(): void
    {
        $this->assertSame(['catalog', 'order_numbers'], $this->lockRows($this->store->id), 'the fixture store');

        $other = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Second Store', 'slug' => 'second-store', 'status' => 'active']);
        $this->assertSame(['catalog', 'order_numbers'], $this->lockRows($other->id), 'a store created later');
        $this->assertSame(4, DB::table('store_locks')->count(), 'two rows per store, nothing else');
    }

    public function test_deleting_a_store_deletes_its_lock_rows(): void
    {
        $org = Organization::create(['name' => 'Short-lived Org', 'status' => 'active', 'billing_cycle' => 'monthly']);
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Short-lived', 'slug' => 'short-lived', 'status' => 'active']);
        $this->assertCount(2, $this->lockRows($store->id));

        $store->delete();

        $this->assertSame([], $this->lockRows($store->id), 'ON DELETE CASCADE');
        $this->assertSame(['catalog', 'order_numbers'], $this->lockRows($this->store->id), 'other stores keep theirs');
    }

    // ------------------------------------------------------------------ orders: the order-number lock

    public function test_an_order_create_takes_the_order_number_lock_first_and_numbers_orders_as_before(): void
    {
        $sql = $this->transactionOf(fn () => $this->createOrder([$this->line($this->shirt, 1)]));

        $this->assertMatchesRegularExpression(self::ORDER_NUMBERS_LOCK, $sql[0], 'the first statement of the transaction');
        $this->assertGreaterThan(0, $this->first($sql, self::NEXT_NUMBER), 'the number is read under the lock');
        $this->assertSame([], preg_grep(self::STORE_ROW_LOCK, $sql), 'the store row is not locked');
        $this->assertSame([], preg_grep('/^(insert into|update|delete from) "store_locks"/', $sql), 'the lock row is only read');

        $this->createOrder([$this->line($this->shirt, 1)]);
        $this->assertSame(['ORD-0001', 'ORD-0002'], Order::orderBy('id')->pluck('order_number')->all());
    }

    public function test_a_duplicate_takes_the_order_number_lock_first(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)]);
        $sql = $this->transactionOf(fn () => $this->post("{$this->s()}/orders/{$order->id}/duplicate")->assertRedirect());

        $this->assertMatchesRegularExpression(self::ORDER_NUMBERS_LOCK, $sql[0]);
        $this->assertGreaterThan(0, $this->first($sql, self::NEXT_NUMBER));
        $this->assertSame(['ORD-0001', 'ORD-0002'], Order::orderBy('id')->pluck('order_number')->all());
    }

    public function test_m4_a_deleted_orders_number_is_never_given_again(): void
    {
        $this->createOrder([$this->line($this->shirt, 1)]);
        $newest = $this->createOrder([$this->line($this->shirt, 1)]);
        $this->delete("{$this->s()}/orders/{$newest->id}")->assertSessionHas('success', 'Order deleted.');

        $next = $this->createOrder([$this->line($this->shirt, 1)]);
        $this->assertSame('ORD-0003', $next->order_number, 'not ORD-0002 again');
        $copy = (function () use ($next) {
            $before = (int) Order::withTrashed()->max('id');
            $this->post("{$this->s()}/orders/{$next->id}/duplicate")->assertRedirect();

            return Order::where('id', '>', $before)->sole();
        })();
        $this->assertSame('ORD-0004', $copy->order_number);
    }

    public function test_an_order_edit_takes_no_store_lock(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)]);
        $page = json_decode(json_encode($this->get("{$this->s()}/orders/{$order->id}/edit")->viewData('page')), true)['props'];
        $sql = $this->transactionOf(fn () => $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload([$this->line($this->shirt, 2)],
            ['order_version' => $page['orderVersion']]))->assertSessionHasNoErrors());

        $this->assertSame([], preg_grep('/ from "(store_locks|stores)" /', $sql), 'unchanged: an edit locks the order, its lines and its stock rows');
    }

    public function test_without_its_lock_row_an_order_locks_the_store_row_instead_and_logs_a_warning(): void
    {
        DB::table('store_locks')->where('store_id', $this->store->id)->where('name', 'order_numbers')->delete();
        Log::spy();

        $sql = $this->transactionOf(fn () => $this->createOrder([$this->line($this->shirt, 1)]));

        $this->assertMatchesRegularExpression('/^select \* from "store_locks" where "store_id" = \? and "name" = \? limit 1/', $sql[0], 'the lock row is looked for first');
        $this->assertMatchesRegularExpression(self::STORE_ROW_LOCK, $sql[1], 'then the store row is locked (the lock before A2)');
        $this->assertGreaterThan(1, $this->first($sql, self::NEXT_NUMBER));
        $this->assertSame([], preg_grep('/^insert into "store_locks"/', $sql), 'the missing row is not created in the order transaction');
        $this->assertSame(['catalog'], $this->lockRows($this->store->id), 'nor afterwards');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_contains($message, 'lock row')
            && $context === ['store_id' => $this->store->id, 'lock' => 'order_numbers']);
        $this->assertSame('ORD-0001', Order::sole()->order_number);
    }

    // ------------------------------------------------------------------ SKUs and purchases: the catalog lock

    public function test_a_product_create_takes_the_catalog_lock_first(): void
    {
        $sql = $this->transactionOf(fn () => $this->post($this->s() . '/products', $this->newProductForm(['name' => 'Mug', 'sku' => '', 'type' => 'simple']))
            ->assertSessionHasNoErrors());

        $this->assertMatchesRegularExpression(self::CATALOG_LOCK, $sql[0]);
        $this->assertSame([], preg_grep(self::STORE_ROW_LOCK, $sql), 'the store row is not locked');
        $this->assertNotSame('', (string) Product::where('name', 'Mug')->sole()->sku, 'an SKU was generated under the lock');
    }

    public function test_a_purchase_that_creates_a_product_takes_the_catalog_lock_and_one_that_does_not_takes_none(): void
    {
        $sql = $this->transactionOf(fn () => $this->createPurchase([['mode' => 'new_simple', 'name' => 'Bought Mug', 'sku' => 'BMUG', 'qty' => 6,
            'cost' => 30.5, 'selling_price' => 60.5, 'gst_percent' => 5]]));
        $this->assertMatchesRegularExpression(self::CATALOG_LOCK, $sql[0], 'creating a product: the catalog lock first');
        $this->assertSame([], preg_grep(self::STORE_ROW_LOCK, $sql));

        $sql = $this->transactionOf(fn () => $this->createPurchase([$this->existingSimpleCard($this->shirt, 2)]));
        $this->assertSame([], preg_grep('/ from "(store_locks|stores)" /', $sql), 'existing products only: no store lock, as before');
    }

    public function test_without_its_catalog_row_a_product_create_locks_the_store_row_instead(): void
    {
        DB::table('store_locks')->where('store_id', $this->store->id)->where('name', 'catalog')->delete();
        Log::spy();

        $sql = $this->transactionOf(fn () => $this->post($this->s() . '/products', $this->newProductForm(['name' => 'Bowl', 'sku' => 'BOWL', 'type' => 'simple']))
            ->assertSessionHasNoErrors());

        $this->assertMatchesRegularExpression(self::STORE_ROW_LOCK, $sql[1], 'the store row after the missing lock row');
        $this->assertSame([], preg_grep('/^insert into "store_locks"/', $sql));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => $context === ['store_id' => $this->store->id, 'lock' => 'catalog']);
        $this->assertSame(1, Product::where('sku', 'BOWL')->count());
    }
}
