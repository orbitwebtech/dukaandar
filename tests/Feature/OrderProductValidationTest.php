<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Critical bug 2: order lines must use this store's products, a variant must belong to the chosen
 * product (and store), and new lines need an Active product (not Draft, not archived).
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class OrderProductValidationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';

    private User $owner;
    private Store $store;
    private Store $otherStore;
    private Customer $customer;
    private Product $shirt;          // store A, simple, active, stock 10
    private Product $saree;          // store A, variable, active
    private ProductVariant $red;     // saree variant, stock 5
    private Product $kurta;          // store A, variable, active (other product)
    private ProductVariant $kurtaM;  // kurta variant, stock 7
    private Product $draft;          // store A, draft
    private Product $foreign;        // store B, simple, stock 20
    private ProductVariant $foreignVariant; // store B variant, stock 9

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->otherStore = Store::create(['organization_id' => $org->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Test Customer', 'whatsapp' => '919999999999']);

        $this->shirt = $this->product($this->store, ['name' => 'Linen Shirt', 'selling_price' => 250.5, 'stock_qty' => 10]);
        $this->saree = $this->product($this->store, ['name' => 'Silk Saree', 'type' => 'variable', 'selling_price' => null, 'stock_qty' => 0]);
        $this->red = $this->variant($this->saree, ['Color' => 'Red'], 900.5, 5);
        $this->kurta = $this->product($this->store, ['name' => 'Cotton Kurta', 'type' => 'variable', 'selling_price' => null, 'stock_qty' => 0]);
        $this->kurtaM = $this->variant($this->kurta, ['Size' => 'M'], 400.5, 7);
        $this->draft = $this->product($this->store, ['name' => 'Draft Dupatta', 'selling_price' => 99.5, 'stock_qty' => 10, 'status' => 'draft']);
        $this->foreign = $this->product($this->otherStore, ['name' => 'Store B Shawl', 'selling_price' => 500.5, 'stock_qty' => 20]);
        $foreignVar = $this->product($this->otherStore, ['name' => 'Store B Lehenga', 'type' => 'variable', 'selling_price' => null, 'stock_qty' => 0]);
        $this->foreignVariant = $this->variant($foreignVar, ['Size' => 'L'], 1500.5, 9);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ creating

    public function test_an_order_with_this_stores_products_is_created_and_moves_their_stock(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)], ['status' => 'delivered']);

        $this->assertCount(2, $order->items);
        $this->assertSame(8, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame(4, (int) $this->red->fresh()->stock_qty);
    }

    public function test_another_stores_product_is_rejected_and_its_stock_never_changes(): void
    {
        $before = $this->counts();

        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1), $this->line($this->foreign, 3)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['items.1.product_id' => 'The selected product is not available in this store.'])
            ->assertSessionHas('error', 'The selected product is not available in this store.');

        $this->assertSame($before, $this->counts(), 'no order, line or customer created');
        $this->assertSame(20, (int) $this->foreign->fresh()->stock_qty, 'other store stock untouched');
        $this->assertSame(10, (int) $this->shirt->fresh()->stock_qty, 'nothing applied for the valid line either');
    }

    public function test_another_stores_variant_is_rejected(): void
    {
        $before = $this->counts();

        // Variant of store B under store A's variable product, and store B's variant with its own (store B) product
        $this->post(self::A . '/orders', $this->payload([$this->line($this->saree, 1, $this->foreignVariant)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['items.0.variant_id' => 'The selected variant does not belong to Silk Saree.']);
        $this->post(self::A . '/orders', $this->payload([$this->line($this->foreignVariant->product, 1, $this->foreignVariant)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['items.0.product_id' => 'The selected product is not available in this store.']);

        $this->assertSame($before, $this->counts());
        $this->assertSame(9, (int) $this->foreignVariant->fresh()->stock_qty);
    }

    public function test_a_variant_of_a_different_product_is_rejected(): void
    {
        $before = $this->counts();

        $this->post(self::A . '/orders', $this->payload([$this->line($this->saree, 1, $this->kurtaM)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['items.0.variant_id' => 'The selected variant does not belong to Silk Saree.']);
        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1, $this->kurtaM)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['items.0.variant_id' => 'The selected variant does not belong to Linen Shirt.']);

        $this->assertSame($before, $this->counts());
        $this->assertSame(7, (int) $this->kurtaM->fresh()->stock_qty);
        $this->assertSame(10, (int) $this->shirt->fresh()->stock_qty);
    }

    public function test_draft_products_are_rejected(): void
    {
        $before = $this->counts();

        $this->post(self::A . '/orders', $this->payload([$this->line($this->draft, 1)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['items.0.product_id' => 'Draft Dupatta is a draft product. Make it Active before adding it to an order.']);

        $this->assertSame($before, $this->counts());
        $this->assertSame(10, (int) $this->draft->fresh()->stock_qty);
    }

    public function test_archived_products_are_rejected(): void
    {
        $this->createOrder([$this->line($this->shirt, 1)]);          // history, so delete archives it
        $this->delete(self::A . "/products/{$this->shirt->id}")->assertRedirect();
        $this->assertTrue(Product::withTrashed()->find($this->shirt->id)->trashed());
        $before = $this->counts();

        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['items.0.product_id' => "Linen Shirt has been archived and can't be added to an order."]);

        $this->assertSame($before, $this->counts());
        $this->assertSame(10, (int) Product::withTrashed()->find($this->shirt->id)->stock_qty);
    }

    public function test_cancelled_orders_are_validated_too(): void
    {
        $this->post(self::A . '/orders', $this->payload([$this->line($this->foreign, 1)], ['status' => 'cancelled']))
            ->assertSessionHasErrors('items.0.product_id');
        $this->assertSame(0, Order::count());
    }

    public function test_a_new_customer_is_not_created_when_the_products_are_rejected(): void
    {
        $this->post(self::A . '/orders', $this->payload([$this->line($this->foreign, 1)], ['customer_id' => null, 'new_customer' => ['name' => 'Walk-in', 'whatsapp' => '9876543210']]))
            ->assertSessionHasErrors('items.0.product_id');
        $this->assertSame(0, Customer::where('name', 'Walk-in')->count());
    }

    // ------------------------------------------------------------------ updating

    public function test_updating_an_order_rejects_another_stores_product_and_changes_nothing(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'delivered']);
        $snapshot = $this->snapshot($order);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 2), $this->line($this->foreign, 4)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['items.1.product_id' => 'The selected product is not available in this store.']);
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->foreign, 2)], ['status' => 'delivered']))
            ->assertSessionHasErrors('items.0.product_id');

        $this->assertSame($snapshot, $this->snapshot($order));
        $this->assertSame(8, (int) $this->shirt->fresh()->stock_qty, 'delivered stock not reverted / re-applied');
        $this->assertSame(20, (int) $this->foreign->fresh()->stock_qty);
    }

    public function test_updating_an_order_rejects_a_variant_of_another_product_or_store(): void
    {
        $order = $this->createOrder([$this->line($this->saree, 1, $this->red)], ['status' => 'delivered']);
        $snapshot = $this->snapshot($order);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->saree, 1, $this->kurtaM)], ['status' => 'delivered']))
            ->assertSessionHasErrors('items.0.variant_id');
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->saree, 1, $this->foreignVariant)], ['status' => 'delivered']))
            ->assertSessionHasErrors('items.0.variant_id');

        $this->assertSame($snapshot, $this->snapshot($order));
        $this->assertSame([4, 7, 9], [(int) $this->red->fresh()->stock_qty, (int) $this->kurtaM->fresh()->stock_qty, (int) $this->foreignVariant->fresh()->stock_qty]);
    }

    public function test_updating_an_order_rejects_adding_a_draft_or_archived_product_as_a_new_line(): void
    {
        $other = $this->product($this->store, ['name' => 'Old Stole', 'selling_price' => 50.5, 'stock_qty' => 5]);
        $this->createOrder([$this->line($other, 1)]);
        $this->delete(self::A . "/products/{$other->id}")->assertRedirect(); // archived
        $order = $this->createOrder([$this->line($this->shirt, 1)]);
        $snapshot = $this->snapshot($order);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 1), $this->line($this->draft, 1)]))
            ->assertSessionHasErrors('items.1.product_id');
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 1), $this->line($other, 1)]))
            ->assertSessionHasErrors(['items.1.product_id' => "Old Stole has been archived and can't be added to an order."]);

        $this->assertSame($snapshot, $this->snapshot($order));
    }

    public function test_an_order_whose_saved_product_later_became_draft_or_archived_can_still_be_edited(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1), $this->line($this->saree, 1, $this->red)]);
        $this->shirt->update(['status' => 'draft']);
        $this->saree->delete(); // archive

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)], ['notes' => 'edited']))
            ->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $order->fresh()->load('items');
        $this->assertSame('edited', $fresh->notes);
        $this->assertSame([2, 1], $fresh->items->sortBy('id')->pluck('qty')->map(fn ($q) => (int) $q)->values()->all());
    }

    public function test_updating_with_this_stores_active_products_still_works(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'delivered']);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 3), $this->line($this->kurta, 2, $this->kurtaM)], ['status' => 'delivered']))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(7, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame(5, (int) $this->kurtaM->fresh()->stock_qty);
    }

    public function test_a_new_customer_is_not_created_when_an_update_is_rejected(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)]);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->foreign, 1)], ['customer_id' => null, 'new_customer' => ['name' => 'Walk-in 2', 'whatsapp' => '9876500000']]))
            ->assertSessionHasErrors('items.0.product_id');
        $this->assertSame(0, Customer::where('name', 'Walk-in 2')->count());
    }

    // ----------------------------------------------------------------- duplicating

    public function test_duplicating_an_order_with_an_archived_or_draft_product_is_blocked(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1), $this->line($this->saree, 1, $this->red)]);
        $this->shirt->update(['status' => 'draft']);
        $count = Order::count();

        $this->post(self::A . "/orders/{$order->id}/duplicate")
            ->assertRedirect()->assertSessionHas('error', "This order can't be duplicated: it contains products that are archived or not active (Linen Shirt).");
        $this->assertSame($count, Order::count());

        $this->shirt->update(['status' => 'active']);
        $this->saree->delete();
        $this->post(self::A . "/orders/{$order->id}/duplicate")->assertSessionHas('error');
        $this->assertSame($count, Order::count());
    }

    public function test_duplicating_an_order_with_active_products_still_works(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1), $this->line($this->saree, 1, $this->red)]);

        $this->post(self::A . "/orders/{$order->id}/duplicate")->assertRedirect()->assertSessionMissing('error');

        $copy = Order::latest('id')->first();
        $this->assertNotSame($order->id, $copy->id);
        $this->assertSame(2, $copy->items()->count());
    }

    // ---------------------------------------------------------------- helpers

    private function product(Store $store, array $attributes): Product
    {
        return Product::create($attributes + [
            'store_id' => $store->id, 'type' => 'simple', 'sku' => 'SKU-' . uniqid(),
            'tax_rate' => 0, 'stock_qty' => 50, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);
    }

    private function variant(Product $product, array $attributes, float $price, int $stock): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $product->id, 'store_id' => $product->store_id, 'sku' => 'V-' . uniqid(),
            'attributes' => $attributes, 'price' => $price, 'cost_price' => 10, 'stock_qty' => $stock,
        ]);
    }

    private function line(Product $product, int $qty, ?ProductVariant $variant = null): array
    {
        return [
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'qty' => $qty,
            'unit_price' => (float) ($variant?->price ?? $product->selling_price),
        ];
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

        return Order::where('id', '>', $before)->firstOrFail()->load(['items' => fn ($q) => $q->orderBy('id')]);
    }

    private function counts(): array
    {
        return [Order::count(), OrderItem::count(), Customer::count()];
    }

    private function snapshot(Order $order): array
    {
        return [
            Order::whereKey($order->id)->first()->getAttributes(),
            OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }
}
