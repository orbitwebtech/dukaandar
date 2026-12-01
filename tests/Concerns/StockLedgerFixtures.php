<?php

namespace Tests\Concerns;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Shared fixtures and ledger assertions for the stock movement history tests (P1). Fixture products are created
 * directly with models, outside the app's flows, so they start WITHOUT ledger rows: their "starting stock" is the
 * fixture value, and every movement the tests cause must chain from it.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
trait StockLedgerFixtures
{
    use BuildsIsolatedSqliteSchema;

    protected User $owner;
    protected Store $store;
    protected Customer $customer;
    protected Customer $customer2;
    protected Product $shirt;   // simple, stock 50
    protected Product $cap;     // simple, stock 10
    protected Product $saree;   // variable
    protected ProductVariant $red;    // stock 20
    protected ProductVariant $blue;   // stock 20
    protected ProductVariant $green;  // stock 20

    protected function setUpLedgerFixtures(): void
    {
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Ledger Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Ledger Owner', 'email' => 'ledger-owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Ledger Store', 'slug' => 'ledger-store', 'status' => 'active']);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha', 'whatsapp' => '919999999991']);
        $this->customer2 = Customer::create(['store_id' => $this->store->id, 'name' => 'Ravi', 'whatsapp' => '919999999992']);

        $this->shirt = $this->product(['name' => 'Cotton Shirt', 'sku' => 'SHIRT', 'stock_qty' => 50]);
        $this->cap = $this->product(['name' => 'Cap', 'sku' => 'CAP', 'stock_qty' => 10]);
        $this->saree = $this->product(['name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'selling_price' => null, 'stock_qty' => 0]);
        $this->red = $this->variant($this->saree, 'SAREE-RED', ['Color' => 'Red', 'Size' => 'M']);
        $this->blue = $this->variant($this->saree, 'SAREE-BLUE', ['Color' => 'Blue', 'Size' => 'M']);
        $this->green = $this->variant($this->saree, 'SAREE-GREEN', ['Color' => 'Green', 'Size' => 'L']);

        $this->actingAs($this->owner);
    }

    protected function s(): string
    {
        return '/store/' . $this->store->slug;
    }

    protected function product(array $attributes, ?Store $store = null): Product
    {
        return Product::create($attributes + [
            'store_id' => ($store ?? $this->store)->id, 'type' => 'simple', 'tax_rate' => 0, 'cost_price' => 40.25,
            'selling_price' => 99.5, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);
    }

    protected function variant(Product $parent, string $sku, array $attributes, int $stock = 20): ProductVariant
    {
        return ProductVariant::create(['product_id' => $parent->id, 'store_id' => $parent->store_id, 'sku' => $sku, 'attributes' => $attributes,
            'price' => 300.5, 'cost_price' => 150.25, 'stock_qty' => $stock, 'low_stock_threshold' => 5]);
    }

    protected function line(Product $product, int $qty, ?ProductVariant $variant = null): array
    {
        return ['product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => $qty,
            'unit_price' => (float) ($variant?->price ?? $product->selling_price)];
    }

    protected function orderPayload(array $items, array $over = []): array
    {
        return $over + ['customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => $items, 'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered'];
    }

    protected function createOrder(array $items, array $over = []): Order
    {
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->orderPayload($items, $over))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->sole();
    }

    protected function quick(Order $order, string $status)
    {
        return $this->patch($this->s() . "/orders/{$order->id}/quick", ['status' => $status, 'payment_status' => 'paid', 'payment_method' => 'cash']);
    }

    /** Product form payload with the keys the real form always sends (edit: stock_qty_original = stock when opened). */
    protected function productForm(Product $product, array $over = []): array
    {
        $product = $product->fresh('variants');

        return $over + [
            'name' => $product->name, 'sku' => $product->sku, 'barcode' => '', 'type' => $product->type, 'category_id' => null,
            'description' => '', 'cost_price' => $product->cost_price, 'tax_rate' => 0, 'selling_price' => $product->selling_price,
            'stock_qty' => (int) $product->stock_qty, 'stock_qty_original' => (int) $product->stock_qty,
            'low_stock_threshold' => $product->low_stock_threshold, 'status' => $product->status,
            'variants' => $product->variants->sortBy('id')->values()->map(fn ($v) => [
                'id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => (int) $v->stock_qty, 'stock_qty_original' => (int) $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold,
                'is_default' => (bool) $v->is_default,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all(),
            ])->all(),
        ];
    }

    protected function purchasePayload(array $cards, array $over = []): array
    {
        return $over + ['supplier' => 'Ledger Supplier', 'purchase_date' => now()->toDateString(), 'items' => $cards];
    }

    protected function existingSimpleCard(Product $product, int $qty, float $cost = 45.5): array
    {
        return ['mode' => 'existing_simple', 'product_id' => $product->id, 'qty' => $qty, 'cost' => $cost, 'gst_percent' => 0,
            'update_cost_price' => false, 'selling_price' => null];
    }

    protected function existingVariableCard(Product $product, array $rows): array
    {
        return ['mode' => 'existing_variable', 'product_id' => $product->id, 'gst_percent' => 0,
            'variants' => array_map(fn ($r) => ['variant_id' => $r[0]->id, 'qty' => $r[1], 'cost' => $r[2] ?? 150.75, 'update_cost_price' => false, 'selling_price' => null], $rows)];
    }

    protected function createPurchase(array $cards): Purchase
    {
        $before = (int) Purchase::max('id');
        $this->post($this->s() . '/purchases', $this->purchasePayload($cards))->assertSessionHasNoErrors()->assertRedirect();

        return Purchase::where('id', '>', $before)->sole();
    }

    /** Ledger rows of one stock row (a simple product, or one variant), oldest first. */
    protected function movementsOf(Product|ProductVariant $row): Collection
    {
        return StockMovement::query()
            ->when($row instanceof ProductVariant,
                fn ($q) => $q->where('variant_id', $row->id),
                fn ($q) => $q->where('product_id', $row->id)->whereNull('variant_id'))
            ->orderBy('id')->get();
    }

    /** [type, quantity_change, balance_after] of each ledger row of a stock row. */
    protected function ledgerOf(Product|ProductVariant $row): array
    {
        return $this->movementsOf($row)->map(fn ($m) => [$m->type, $m->quantity_change, $m->balance_after])->all();
    }

    /**
     * The stock row's movements chain from $start: each balance_after = previous balance + quantity_change, no row has
     * a zero change, and the last balance equals the CURRENT stock (= start + sum of changes).
     */
    protected function assertChains(Product|ProductVariant $row, int $start): void
    {
        $balance = $start;
        foreach ($this->movementsOf($row) as $m) {
            $this->assertNotSame(0, $m->quantity_change, "movement #{$m->id} has a zero change");
            $balance += $m->quantity_change;
            $this->assertSame($balance, $m->balance_after, "movement #{$m->id} ({$m->type}) balance");
            $this->assertSame((int) $row->store_id, (int) $m->store_id, "movement #{$m->id} store");
        }
        $this->assertSame($balance, (int) $row->fresh()->stock_qty, 'current stock = start + sum of recorded changes');
    }
}
