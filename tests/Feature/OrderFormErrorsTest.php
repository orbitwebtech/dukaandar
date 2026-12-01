<?php

namespace Tests\Feature;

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
 * Orders audit H3 (server side): a refused order must tell the user why.
 *  - A stock refusal on create / edit keeps its per-line errors (items.N.qty) AND puts the first one in the top banner
 *    (flash "error"), like the product refusals already do - the order form jumps to the top after a refused save.
 *  - An order without a customer (none chosen, or the chosen one cleared on edit) and an incomplete quick-add get
 *    readable messages instead of "The new customer.name field is required when customer id is not present."
 * The other refusals (C1 customer, H4 WhatsApp, product checks) are unchanged.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class OrderFormErrorsTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';
    private const NAME_MSG = "Enter the new customer's name.";
    private const WHATSAPP_MSG = "Enter the new customer's WhatsApp number.";

    private User $owner;
    private Store $store;
    private Customer $asha;
    private Product $shirt;   // simple, stock 10
    private Product $kurta;   // simple, stock 5

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Org A', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner A', 'email' => 'owner-a@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->asha = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha', 'whatsapp' => '+919876543210']);
        $this->shirt = $this->product('Linen Shirt', 10);
        $this->kurta = $this->product('Cotton Kurta', 5);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ stock refusals (Fix-2)

    /** Stock refusal on Create: the line error stays, and the banner explains why nothing was saved */
    public function test_a_stock_refusal_on_create_also_shows_the_message_in_the_banner(): void
    {
        $before = $this->counts();

        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 11)]))
            ->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Linen Shirt'])
            ->assertSessionHas('error', 'Only 10 in stock for Linen Shirt');

        $this->assertSame($before, $this->counts(), 'nothing saved');
        $this->assertSame(10, (int) $this->shirt->fresh()->stock_qty);
    }

    /** Stock refusal on Edit */
    public function test_a_stock_refusal_on_edit_also_shows_the_message_in_the_banner(): void
    {
        $order = $this->createOrder($this->payload([$this->line($this->shirt, 1)], ['status' => 'confirmed']));
        $snapshot = $this->snapshot($order);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 11)], ['status' => 'confirmed']))
            ->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Linen Shirt'])
            ->assertSessionHas('error', 'Only 10 in stock for Linen Shirt');

        $this->assertSame($snapshot, $this->snapshot($order), 'order unchanged');
    }

    /** Several refused lines: each keeps its own message; the banner shows the first */
    public function test_with_several_refused_lines_each_keeps_its_message_and_the_banner_shows_the_first(): void
    {
        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 11), $this->line($this->kurta, 6)]))
            ->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Linen Shirt', 'items.1.qty' => 'Only 5 in stock for Cotton Kurta'])
            ->assertSessionHas('error', 'Only 10 in stock for Linen Shirt');
    }

    // ------------------------------------------------------------------ missing customer / quick-add messages (Fix-4)

    /** No customer chosen and no quick-add on Create */
    public function test_creating_an_order_without_any_customer_is_refused_with_readable_messages(): void
    {
        $before = $this->counts();
        $transactions = $this->countTransactions();

        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1)], ['customer_id' => null]))
            ->assertSessionHasErrors(['new_customer.name' => self::NAME_MSG, 'new_customer.whatsapp' => self::WHATSAPP_MSG]);

        $this->assertSame(0, $transactions(), 'refused by validation, before any transaction');
        $this->assertSame($before, $this->counts());
    }

    /** The chosen customer cleared (the picker's x) on Edit */
    public function test_editing_an_order_with_the_customer_cleared_is_refused_with_readable_messages(): void
    {
        $order = $this->createOrder($this->payload([$this->line($this->shirt, 1)], ['status' => 'confirmed']));
        $snapshot = $this->snapshot($order);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line($this->shirt, 1)], ['customer_id' => null, 'status' => 'confirmed']))
            ->assertSessionHasErrors(['new_customer.name' => self::NAME_MSG, 'new_customer.whatsapp' => self::WHATSAPP_MSG]);

        $this->assertSame($snapshot, $this->snapshot($order), 'order unchanged');
        $this->assertSame($this->asha->id, (int) $order->fresh()->customer_id);
    }

    /** Quick-add opened but left empty */
    public function test_an_empty_quick_add_gets_the_readable_messages(): void
    {
        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1)], ['customer_id' => null, 'new_customer' => ['name' => '', 'whatsapp' => '']]))
            ->assertSessionHasErrors(['new_customer.name' => self::NAME_MSG, 'new_customer.whatsapp' => self::WHATSAPP_MSG]);
    }

    /** A half-filled quick-add names only the missing field */
    public function test_a_half_filled_quick_add_names_only_the_missing_field(): void
    {
        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1)], ['customer_id' => null, 'new_customer' => ['name' => 'Meera', 'whatsapp' => '']]))
            ->assertSessionHasErrors(['new_customer.whatsapp' => self::WHATSAPP_MSG])
            ->assertSessionDoesntHaveErrors(['new_customer.name']);

        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1)], ['customer_id' => null, 'new_customer' => ['name' => '', 'whatsapp' => '9812345678']]))
            ->assertSessionHasErrors(['new_customer.name' => self::NAME_MSG])
            ->assertSessionDoesntHaveErrors(['new_customer.whatsapp']);
    }

    // ------------------------------------------------------------------ unchanged refusals

    /** C1, H4 and the product refusal keep their own messages; a valid order still saves without any banner */
    public function test_the_other_order_refusals_and_a_valid_order_are_unchanged(): void
    {
        $other = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);
        $foreignCustomer = Customer::create(['store_id' => $other->id, 'name' => 'Bina', 'whatsapp' => '+919811111111']);
        $foreignProduct = Product::create(['store_id' => $other->id, 'name' => 'Store B Shawl', 'type' => 'simple', 'sku' => 'SKU-B', 'selling_price' => 100, 'tax_rate' => 0, 'stock_qty' => 9, 'low_stock_threshold' => 5, 'status' => 'active']);

        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1)], ['customer_id' => $foreignCustomer->id]))
            ->assertSessionHasErrors(['customer_id' => 'The selected customer is not available in this store.']);
        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 1)], ['customer_id' => null, 'new_customer' => ['name' => 'Asha Again', 'whatsapp' => '9876543210']]))
            ->assertSessionHasErrors(['new_customer.whatsapp' => 'This WhatsApp number already belongs to Asha. Select them from the customer list instead.']);
        $this->post(self::A . '/orders', $this->payload([$this->line($foreignProduct, 1)]))
            ->assertSessionHasErrors(['items.0.product_id' => 'The selected product is not available in this store.'])
            ->assertSessionHas('error', 'The selected product is not available in this store.');

        $this->post(self::A . '/orders', $this->payload([$this->line($this->shirt, 2)]))
            ->assertSessionHasNoErrors()->assertSessionMissing('error')->assertSessionHas('success');
        $this->assertSame(8, (int) $this->shirt->fresh()->stock_qty);
    }

    // ---------------------------------------------------------------- helpers

    private function product(string $name, int $stock): Product
    {
        return Product::create(['store_id' => $this->store->id, 'name' => $name, 'type' => 'simple', 'sku' => 'SKU-' . strtoupper(str_replace(' ', '-', $name)),
            'selling_price' => 250.5, 'tax_rate' => 0, 'stock_qty' => $stock, 'low_stock_threshold' => 5, 'status' => 'active']);
    }

    private function line(Product $product, int $qty): array
    {
        return ['product_id' => $product->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => (float) $product->selling_price];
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
            'status' => 'delivered',
        ];
    }

    private function createOrder(array $payload): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::A . '/orders', $payload)->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail();
    }

    private function countTransactions(): \Closure
    {
        $count = 0;
        Event::listen(TransactionBeginning::class, function () use (&$count) { $count++; });

        return function () use (&$count) { return $count; };
    }

    private function counts(): array
    {
        return [Order::count(), OrderItem::count(), Customer::withTrashed()->count()];
    }

    private function snapshot(Order $order): array
    {
        return [
            Order::whereKey($order->id)->first()->getAttributes(),
            OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }
}
