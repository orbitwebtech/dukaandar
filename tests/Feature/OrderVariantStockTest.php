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
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Original audit High #8: order stock for a VARIABLE product moves only through a variant.
 *  Fix 1 - a new order line of a variable product must name a variant (items.N.variant_id).
 *  Fix 2 - an old line of a variable product without a variant never touches the unused parent stock_qty.
 *  Fix 3 - when such a line is skipped, the success message says so, with the line count.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class OrderVariantStockTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';
    private const ONE = " Stock for 1 line wasn't adjusted because it has no variant.";

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $shirt;        // simple, stock 20
    private Product $saree;        // variable, parent stock_qty 0 (unused)
    private ProductVariant $red;   // stock 10
    private ProductVariant $blue;  // stock 10

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Test Store', 'slug' => 'test-store', 'status' => 'active']);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Test Customer', 'whatsapp' => '919999999999']);

        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Linen Shirt', 'sku' => 'SHIRT', 'type' => 'simple', 'cost_price' => 100.25,
            'selling_price' => 250.75, 'tax_rate' => 5, 'stock_qty' => 20, 'status' => 'active']);
        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'cost_price' => 300.5,
            'selling_price' => null, 'tax_rate' => 5, 'stock_qty' => 0, 'status' => 'active']);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900.5, 'cost_price' => 500.25, 'stock_qty' => 10]);
        $this->blue = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-BLUE', 'attributes' => ['Color' => 'Blue'], 'price' => 950.5, 'cost_price' => 550.25, 'stock_qty' => 10]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ Fix 1: variant required

    public function test_a_new_order_with_a_variable_product_but_no_variant_is_rejected(): void
    {
        foreach (['delivered', 'cancelled'] as $status) {
            $this->post(self::S . '/orders', $this->payload([$this->line($this->shirt, 1), $this->line($this->saree, 1, null, 900.5)], $status))
                ->assertSessionHasErrors(['items.1.variant_id' => 'Choose a variant of Silk Saree.']);
        }

        $this->assertSame(0, Order::count());
        $this->assertSame([20, 10, 10, 0], $this->stocks());
    }

    public function test_adding_a_new_variable_line_without_a_variant_on_update_is_rejected(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], 'delivered');   // shirt 18
        $before = $this->rows($order);

        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 2), $this->line($this->saree, 1, null, 900.5)], 'delivered'))
            ->assertSessionHasErrors(['items.1.variant_id' => 'Choose a variant of Silk Saree.']);

        $this->assertSame($before, $this->rows($order));
        $this->assertSame([18, 10, 10, 0], $this->stocks());
    }

    public function test_an_old_variant_less_line_does_not_let_a_second_one_in(): void
    {
        $order = $this->legacyOrder('delivered', [[$this->saree, 3, null]]);
        $before = $this->rows($order);

        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->saree, 3, null, 900.5), $this->line($this->saree, 1, null, 900.5)], 'delivered'))
            ->assertSessionHasErrors(['items.1.variant_id' => 'Choose a variant of Silk Saree.']);
        $this->assertSame($before, $this->rows($order));

        // the saved line alone (any qty) is still fine; a new line WITH a variant is fine too
        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->saree, 4, null, 900.5), $this->line($this->saree, 1, $this->blue)], 'delivered'))
            ->assertSessionHasNoErrors();
        $this->assertSame([20, 10, 9, 0], $this->stocks(), 'blue -1; the variant-less line moves nothing');
    }

    public function test_a_saved_line_of_an_archived_product_covers_only_itself(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], 'confirmed');
        $this->shirt->delete();                                            // archived (has order history)

        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 1), $this->line($this->shirt, 2)], 'confirmed'))
            ->assertSessionHasErrors(['items.1.product_id' => "Linen Shirt has been archived and can't be added to an order."]);
        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 2)], 'confirmed', ['notes' => 'ok']))
            ->assertSessionHasNoErrors();
    }

    // --------------------------------------------- valid variant and simple stock unchanged

    public function test_variant_and_simple_stock_move_exactly_as_before_through_every_operation(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 2, $this->red)], 'delivered', 'Order created successfully.');
        $this->assertSame([18, 8, 10, 0], $this->stocks(), 'create as delivered');

        $this->quick($order, 'confirmed')->assertSessionHas('success', 'Order updated.');
        $this->assertSame([20, 10, 10, 0], $this->stocks(), 'undo delivery');

        $this->quick($order, 'delivered')->assertSessionHas('success', 'Order updated.');
        $this->assertSame([18, 8, 10, 0], $this->stocks(), 'deliver');

        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 3), $this->line($this->saree, 1, $this->red), $this->line($this->saree, 4, $this->blue)], 'delivered'))
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Order updated successfully.');
        $this->assertSame([17, 9, 6, 0], $this->stocks(), 'edit delivered order');

        $this->delete(self::S . "/orders/{$order->id}")->assertSessionHas('success', 'Order deleted.');
        $this->assertSame([20, 10, 10, 0], $this->stocks(), 'delete delivered order');
    }

    // ------------------------------------------- Fix 2 + 3: legacy variant-less lines

    public function test_undoing_and_redelivering_never_touches_parent_stock_and_warns(): void
    {
        $order = $this->legacyOrder('delivered', [[$this->shirt, 2, null], [$this->saree, 3, null], [$this->saree, 1, $this->red]]);

        $this->quick($order, 'confirmed')->assertSessionHas('success', 'Order updated.' . self::ONE);
        $this->assertSame([22, 11, 10, 0], $this->stocks(), 'shirt +2, red +1, saree parent untouched');

        $this->quick($order, 'delivered')->assertSessionHas('success', 'Order updated.' . self::ONE);
        $this->assertSame([20, 10, 10, 0], $this->stocks());
    }

    public function test_editing_an_order_with_a_legacy_line_keeps_it_and_warns_once(): void
    {
        $order = $this->legacyOrder('delivered', [[$this->shirt, 2, null], [$this->saree, 3, null]]);

        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 2), $this->line($this->saree, 3, null, 900.5)], 'delivered', ['notes' => 'edited']))
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Order updated successfully.' . self::ONE);

        $fresh = $order->fresh()->load('items');
        $this->assertSame('edited', $fresh->notes);
        $this->assertSame([[$this->shirt->id, null], [$this->saree->id, null]], $fresh->items->sortBy('id')->map(fn ($i) => [$i->product_id, $i->variant_id])->values()->all());
        $this->assertSame([20, 10, 10, 0], $this->stocks(), 'revert + re-apply: net zero; parent untouched');
    }

    public function test_deleting_a_delivered_order_with_legacy_lines_warns_with_the_line_count(): void
    {
        $order = $this->legacyOrder('delivered', [[$this->saree, 3, null], [$this->saree, 2, null], [$this->shirt, 1, null]]);

        $this->delete(self::S . "/orders/{$order->id}")
            ->assertSessionHas('success', "Order deleted. Stock for 2 lines wasn't adjusted because they have no variant.");

        $this->assertSame([21, 10, 10, 0], $this->stocks());
    }

    public function test_cancelled_and_draft_orders_with_legacy_lines_keep_working(): void
    {
        $cancelled = $this->legacyOrder('cancelled', [[$this->saree, 2, null]]);
        $this->put(self::S . "/orders/{$cancelled->id}", $this->payload([$this->line($this->saree, 2, null, 900.5)], 'cancelled', ['notes' => 'still cancelled']))
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Order updated successfully.');
        $this->delete(self::S . "/orders/{$cancelled->id}")->assertSessionHas('success', 'Order deleted.');

        $draft = $this->legacyOrder('draft', [[$this->saree, 2, null]]);
        $this->quick($draft, 'delivered')->assertSessionHas('success', 'Order updated.' . self::ONE);
        $this->assertSame([20, 10, 10, 0], $this->stocks(), 'no stock moved anywhere; parent stays 0');
    }

    public function test_reports_and_invoice_are_unchanged_by_the_skips(): void
    {
        // The hand-built old order has no tax; with GST 0 an edit recomputes exactly the same totals,
        // so any report difference could only come from the stock handling under test.
        Product::whereIn('id', [$this->shirt->id, $this->saree->id])->update(['tax_rate' => 0]);
        $order = $this->legacyOrder('delivered', [[$this->shirt, 2, null], [$this->saree, 3, null], [$this->saree, 1, $this->red]]);
        $sales = $this->report('sales');
        $profit = $this->report('profit-loss');
        $margin = $this->get(self::S . '/reports/export/margin?' . $this->allTime())->streamedContent();
        $invoice = $this->invoice($order);

        $this->quick($order, 'confirmed');
        $this->quick($order, 'delivered');
        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 2), $this->line($this->saree, 3, null, 900.5), $this->line($this->saree, 1, $this->red)], 'delivered'))
            ->assertSessionHasNoErrors();

        $this->assertSame($sales, $this->report('sales'));
        $this->assertSame($profit, $this->report('profit-loss'));
        $this->assertSame($margin, $this->get(self::S . '/reports/export/margin?' . $this->allTime())->streamedContent());
        $this->assertSame($invoice, $this->invoice($order));
        $this->assertStringContainsString('Silk Saree', $invoice);
    }

    // ---------------------------------------------------------------- helpers

    private function stocks(): array
    {
        return [(int) $this->shirt->fresh()->stock_qty, (int) $this->red->fresh()->stock_qty, (int) $this->blue->fresh()->stock_qty, (int) $this->saree->fresh()->stock_qty];
    }

    private function line(Product $product, int $qty, ?ProductVariant $variant = null, ?float $price = null): array
    {
        return ['product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => $qty, 'unit_price' => $price ?? (float) ($variant?->price ?? $product->selling_price)];
    }

    private function payload(array $items, string $status, array $over = []): array
    {
        return $over + ['customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => $items, 'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status];
    }

    private function createOrder(array $items, string $status, ?string $message = null): Order
    {
        $before = Order::max('id') ?? 0;
        $response = $this->post(self::S . '/orders', $this->payload($items, $status))->assertSessionHasNoErrors()->assertRedirect();
        if ($message !== null) $response->assertSessionHas('success', $message);

        return Order::where('id', '>', $before)->firstOrFail();
    }

    private function quick(Order $order, string $status): TestResponse
    {
        return $this->patch(self::S . "/orders/{$order->id}/quick", ['status' => $status, 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertRedirect();
    }

    /**
     * An order saved before this fix: lines [product, qty, variant]. A variable-product line with no variant is
     * what exists after a simple product with past sales was switched to Variable (or its variant was deleted).
     * Stock is set as if a delivered order had already been applied by the old code (parent untouched here).
     */
    private function legacyOrder(string $status, array $lines): Order
    {
        $subtotal = 0;
        foreach ($lines as [$product, $qty, $variant]) {
            $subtotal += $qty * (float) ($variant?->price ?? $product->selling_price ?? 900.5);
        }
        $order = Order::create(['store_id' => $this->store->id, 'order_number' => Order::generateOrderNumber($this->store->id), 'customer_id' => $this->customer->id,
            'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(), 'subtotal' => $subtotal, 'total' => $subtotal,
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status]);
        foreach ($lines as [$product, $qty, $variant]) {
            $price = (float) ($variant?->price ?? $product->selling_price ?? 900.5);
            OrderItem::create(['order_id' => $order->id, 'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => $variant?->id,
                'qty' => $qty, 'unit_price' => $price, 'line_total' => $qty * $price]);
            if ($status === 'delivered' && ($variant || $product->type === 'simple')) {
                ($variant ?? $product)->decrement('stock_qty', $qty);
            }
        }
        // back to the round starting figures so every test reads from [20, 10, 10, 0]
        $this->shirt->update(['stock_qty' => 20]);
        $this->red->update(['stock_qty' => 10]);

        return $order;
    }

    private function rows(Order $order): array
    {
        return [Order::whereKey($order->id)->first()->getAttributes(), OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all()];
    }

    private function allTime(): string
    {
        return 'period=custom&from=2000-01-01&to=2100-12-31';
    }

    private function report(string $name): array
    {
        $props = json_decode(json_encode($this->get(self::S . "/reports/$name?" . $this->allTime())->assertOk()->viewData('page')), true)['props'];
        unset($props['auth'], $props['flash'], $props['errors']);

        return $props;
    }

    private function invoice(Order $order): string
    {
        return view('invoices.pdf', ['order' => $order->fresh()->load('customer', 'items.product', 'items.variant'), 'settings' => collect()])->render();
    }
}
