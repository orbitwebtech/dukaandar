<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Issue #5: every stock flow takes its row locks in ONE order - first lock (store row, or the order / purchase
 * row), then products in ascending id, then variants in ascending id, then coupon issuances - so no two flows
 * can deadlock on each other. SQLite ignores FOR UPDATE, so these tests check the ORDER of the statements each
 * flow runs inside its transaction (the locking itself is verified on MySQL).
 */
class StockLockOrderTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/store-a';

    // Store Lock A2: the store's dedicated lock rows (store_locks) - order numbers for orders, the catalog for SKUs - replace the store row
    private const ORDER_NUMBERS_LOCK = '/^select \* from "store_locks" where "store_id" = \? and "name" = \? limit 1 \[\d+,"order_numbers"\]$/';
    private const CATALOG_LOCK = '/^select \* from "store_locks" where "store_id" = \? and "name" = \? limit 1 \[\d+,"catalog"\]$/';
    private const ORDER_LOCK = '/^select \* from "orders" where "store_id" = \? and "orders"\."id" = \?/';
    private const LINES_LOCK = '/^select \* from "order_items" where "order_items"\."order_id" = \?/';
    private const PRODUCTS_LOCK = '/^select \* from "products" where "store_id" = \? and "id" in /';
    private const VARIANTS_LOCK = '/^select \* from "product_variants" where "store_id" = \? and "id" in /';
    private const ISSUANCES = '/ from "coupon_issuances"/';
    private const NEXT_NUMBER = '/^select \* from "orders" where "store_id" = \? order by "id" desc limit 1/';
    private const STOCK_WRITE = '/^update "(products|product_variants)" set "stock_qty"/';

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $shirt;
    private Product $saree;
    private ProductVariant $red;
    private ProductVariant $blue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha', 'whatsapp' => '919999999999']);
        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Shirt', 'sku' => 'SHIRT', 'type' => 'simple', 'selling_price' => 100, 'stock_qty' => 50, 'status' => 'active']);
        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'stock_qty' => 0, 'tax_rate' => 0, 'status' => 'active']);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900, 'cost_price' => 500, 'stock_qty' => 50, 'is_default' => true]);
        $this->blue = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-BLUE', 'attributes' => ['Color' => 'Blue'], 'price' => 950, 'cost_price' => 550, 'stock_qty' => 50]);
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Small', 'code' => 'SMALL', 'discount_type' => 'flat', 'discount_value' => 5, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ helpers

    /** The statements (SQL + bindings) run inside the first transaction the action opens. */
    private function transactionOf(callable $action): array
    {
        $log = [];
        Event::listen(TransactionBeginning::class, function () use (&$log) { $log[] = 'BEGIN'; });
        Event::listen(TransactionCommitted::class, function () use (&$log) { $log[] = 'COMMIT'; });
        Event::listen(TransactionRolledBack::class, function () use (&$log) { $log[] = 'ROLLBACK'; });
        DB::listen(function (QueryExecuted $q) use (&$log) { $log[] = $q->sql . ' ' . json_encode($q->bindings); });

        $action();

        $start = array_search('BEGIN', $log, true);
        $this->assertNotFalse($start, 'the operation runs in a transaction');
        $statements = [];
        for ($i = $start + 1; $i < count($log) && !in_array($log[$i], ['BEGIN', 'COMMIT', 'ROLLBACK'], true); $i++) {
            $statements[] = $log[$i];
        }
        $this->assertNotEmpty($statements);

        return $statements;
    }

    private function first(array $statements, string $pattern): int
    {
        foreach ($statements as $i => $sql) {
            if (preg_match($pattern, $sql)) return $i;
        }
        return -1;
    }

    /** Asserts the patterns occur (first occurrence) in this order. */
    private function assertInOrder(array $statements, array $patterns): void
    {
        $previous = -1;
        foreach ($patterns as $pattern) {
            $at = $this->first($statements, $pattern);
            $this->assertGreaterThan($previous, $at, "{$pattern} comes after the previous lock\n" . implode("\n", $statements));
            $previous = $at;
        }
    }

    private function payload(array $lines, string $status = 'delivered', array $over = []): array
    {
        return $over + ['customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status,
            'items' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'variant_id' => ($l[2] ?? null)?->id, 'qty' => $l[1], 'unit_price' => 100], $lines)];
    }

    private function createOrder(array $lines, string $status = 'delivered', array $over = []): Order
    {
        $before = (int) Order::max('id');
        $this->post(self::S . '/orders', $this->payload($lines, $status, $over))->assertSessionHasNoErrors();

        return Order::where('id', '>', $before)->sole();
    }

    // ------------------------------------------------------------------ orders

    public function test_order_create_locks_store_then_products_then_variants_then_issuances(): void
    {
        $sql = $this->transactionOf(fn () => $this->post(self::S . '/orders', $this->payload([[$this->saree, 1, $this->red], [$this->shirt, 1]], 'delivered', ['coupon_code' => 'SMALL']))->assertSessionHasNoErrors());

        $this->assertMatchesRegularExpression(self::ORDER_NUMBERS_LOCK, $sql[0], 'the order-number lock is the first statement');
        $this->assertInOrder($sql, [self::ORDER_NUMBERS_LOCK, self::PRODUCTS_LOCK, self::VARIANTS_LOCK, self::ISSUANCES]);
        $this->assertGreaterThan($this->first($sql, self::ORDER_NUMBERS_LOCK), $this->first($sql, self::NEXT_NUMBER), 'order number read under the order-number lock');
        $this->assertGreaterThan($this->first($sql, self::VARIANTS_LOCK), $this->first($sql, self::STOCK_WRITE));
        $this->assertStringContainsString(json_encode([$this->store->id, $this->shirt->id, $this->saree->id]), $sql[$this->first($sql, self::PRODUCTS_LOCK)], 'products in ascending id');
    }

    public function test_order_edit_locks_the_order_and_lines_then_products_variants_issuances(): void
    {
        $order = $this->createOrder([[$this->shirt, 1], [$this->saree, 1, $this->red]], 'delivered', ['coupon_code' => 'SMALL']);
        $sql = $this->transactionOf(fn () => $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 2], [$this->saree, 1, $this->blue]], 'delivered', ['coupon_code' => 'SMALL']))->assertSessionHasNoErrors());

        $this->assertMatchesRegularExpression(self::ORDER_LOCK, $sql[0], 'the order row is the first statement');
        $this->assertMatchesRegularExpression(self::LINES_LOCK, $sql[1]);
        $this->assertInOrder($sql, [self::ORDER_LOCK, self::PRODUCTS_LOCK, self::VARIANTS_LOCK, self::ISSUANCES]);
        $this->assertGreaterThan($this->first($sql, self::VARIANTS_LOCK), $this->first($sql, self::STOCK_WRITE));
        $this->assertStringContainsString(json_encode([$this->store->id, $this->red->id, $this->blue->id]), $sql[$this->first($sql, self::VARIANTS_LOCK)], 'old and new variants, ascending id');
    }

    public function test_quick_deliver_locks_the_order_then_products_then_variants_before_writing(): void
    {
        $order = $this->createOrder([[$this->shirt, 1], [$this->saree, 1, $this->red]], 'confirmed');
        $sql = $this->transactionOf(fn () => $this->patch(self::S . "/orders/{$order->id}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertSessionHas('success'));

        $this->assertMatchesRegularExpression(self::ORDER_LOCK, $sql[0]);
        $this->assertInOrder($sql, [self::ORDER_LOCK, self::LINES_LOCK, self::PRODUCTS_LOCK, self::VARIANTS_LOCK, '/^update "orders"/', self::STOCK_WRITE]);
    }

    public function test_delete_locks_the_order_then_products_variants_issuances_before_deleting(): void
    {
        $order = $this->createOrder([[$this->shirt, 1], [$this->saree, 1, $this->red]], 'delivered', ['coupon_code' => 'SMALL']);
        $sql = $this->transactionOf(fn () => $this->delete(self::S . "/orders/{$order->id}")->assertSessionHas('success', 'Order deleted.'));

        $this->assertMatchesRegularExpression(self::ORDER_LOCK, $sql[0]);
        // Orders audit M4: the order is soft-deleted (deleted_at set), still after every lock
        $this->assertInOrder($sql, [self::ORDER_LOCK, self::LINES_LOCK, self::PRODUCTS_LOCK, self::VARIANTS_LOCK, self::ISSUANCES, '/^update "orders" set "deleted_at"/']);
    }

    public function test_duplicate_locks_the_store_row_before_reading_the_next_order_number(): void
    {
        $order = $this->createOrder([[$this->shirt, 1]]);
        $sql = $this->transactionOf(fn () => $this->post(self::S . "/orders/{$order->id}/duplicate")->assertRedirect());

        $this->assertMatchesRegularExpression(self::ORDER_NUMBERS_LOCK, $sql[0]);
        $this->assertInOrder($sql, [self::ORDER_NUMBERS_LOCK, self::NEXT_NUMBER, '/^insert into "orders"/']);
    }

    // ------------------------------------------------------------------ Adjust Stock

    public function test_adjust_stock_locks_the_product_then_the_variant_before_writing(): void
    {
        $sql = $this->transactionOf(fn () => $this->post(self::S . "/products/{$this->saree->id}/adjust-stock", ['variant_id' => $this->red->id, 'direction' => 'increase', 'quantity' => 2, 'reason' => 'found_in_count'])->assertSessionHas('success'));

        $this->assertMatchesRegularExpression('/^select \* from "products" where "products"\."id" = \?/', $sql[0], 'the product row first');
        $this->assertMatchesRegularExpression('/^select \* from "product_variants" where "product_variants"\."product_id" = \?/', $sql[1], 'then the variant row');
        $this->assertInOrder($sql, ['/^select \* from "products"/', '/^select \* from "product_variants"/', '/^update "product_variants" set "stock_qty"/', '/^update "products"/']);
    }

    // ------------------------------------------------------------------ product edit (the product row before its variants)

    public function test_product_edit_locks_the_product_row_before_any_variant(): void
    {
        $p = $this->saree->fresh()->load('variants');
        $form = ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => '', 'tax_rate' => 0, 'selling_price' => '', 'stock_qty' => 0, 'stock_qty_original' => 0, 'low_stock_threshold' => 5, 'status' => 'active',
            'variants' => $p->variants->map(fn ($v) => ['id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold, 'is_default' => $v->is_default,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all()])->all()];

        $sql = $this->transactionOf(fn () => $this->put(self::S . "/products/{$p->id}", $form)->assertSessionHasNoErrors());

        $this->assertMatchesRegularExpression(self::CATALOG_LOCK, $sql[0], 'the catalog lock (SKUs) first, where the store row was');
        $this->assertMatchesRegularExpression('/^select \* from "products" where "products"\."id" = \?/', $sql[1], 'then the product row');
        $this->assertGreaterThan(1, $this->first($sql, '/ from "product_variants"/'), 'no variant row before the product row');
        $this->assertSame([50, 50], [(int) $this->red->fresh()->stock_qty, (int) $this->blue->fresh()->stock_qty], 'an unchanged save moves no stock');
    }

    // ------------------------------------------------------------------ purchase bill edit (saved variant line)

    public function test_purchase_edit_locks_products_then_variants_before_moving_stock(): void
    {
        $this->post(self::S . '/purchases', ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => [[
            'mode' => 'existing_variable', 'product_id' => $this->saree->id, 'gst_percent' => 0,
            'variants' => [['variant_id' => $this->red->id, 'qty' => 2, 'cost' => 500, 'update_cost_price' => false, 'selling_price' => null]],
        ]]])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $line = $purchase->items()->sole();
        $this->assertSame(52, (int) $this->red->fresh()->stock_qty);

        // the saved variant line goes up by 1: the path that used to lock the variant first, then the product
        $sql = $this->transactionOf(fn () => $this->put(self::S . "/purchases/{$purchase->id}", ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(),
            'items' => [['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $line->id, 'qty' => 3, 'cost' => 500]]]]])->assertSessionHasNoErrors());

        $productLock = '/^select "id" from "products" where "store_id" = \? and "id" in \(\?\) order by "id" asc ' . preg_quote(json_encode([$this->store->id, $this->saree->id]), '/') . '/';
        $variantLock = '/^select "id" from "product_variants" where "store_id" = \? and "id" in \(\?\) order by "id" asc ' . preg_quote(json_encode([$this->store->id, $this->red->id]), '/') . '/';
        $this->assertMatchesRegularExpression('/^select \* from "purchases" where "purchases"\."id" = \?/', $sql[0], 'the purchase row first, as before');
        $this->assertInOrder($sql, [$productLock, $variantLock, '/^update "product_variants" set "stock_qty" = "stock_qty" \+ \d+/', '/^update "products" set "last_restocked_at"/']);
        $this->assertSame(53, (int) $this->red->fresh()->stock_qty, 'still exactly the difference (+1)');
    }
}
