<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders N8: the order pages send only the customer data they use.
 *
 * Order Show: the customer is id, name, whatsapp (the order / invoice / WhatsApp workflow), reviewed_at (the review
 * reminder) and deleted_at (the "Deleted customer" badge) - nothing else. Order Edit: no customer record at all (the form
 * uses order.customer_id and its own minimal picker list). Checked for the owner and for a member who may work with
 * orders but may NOT read customers (who still gets 403 on the customer pages): none of the customer's private values
 * reaches the page HTML or an Inertia navigation response. The other order pages, the dashboard and the invoice PDF are
 * unchanged.
 */
class OrderCustomerDataExposureTest extends TestCase
{
    use StockLedgerFixtures;

    private const SHOW_FIELDS = ['deleted_at', 'id', 'name', 'reviewed_at', 'whatsapp'];
    /** Distinctive private values: none of them may appear in an order page sent to the browser. */
    private const SECRETS = ['N8-SECRET-ADDRESS-7781', 'N8SECRETCITY', 'N8-SECRET-NOTE-4417', 'N8-SIZE-XXL', '1983-07-19', '2009-11-23', '98765.43', '2001-02-03'];
    private const PRIVATE_KEYS = ['address', 'city', 'birthdate', 'anniversary', 'notes', 'size_pref', 'type', 'total_orders', 'total_spent',
        'last_order_date', 'review_prompt_counter', 'store_id', 'created_at', 'updated_at'];

    private User $clerk;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'delivered']); // as the owner
        // the customer's private profile (written last, so the order's stats update doesn't overwrite it)
        DB::table('customers')->where('id', $this->customer->id)->update([
            'address' => 'N8-SECRET-ADDRESS-7781', 'city' => 'N8SECRETCITY', 'notes' => 'N8-SECRET-NOTE-4417', 'size_pref' => json_encode(['kurta' => 'N8-SIZE-XXL']),
            'birthdate' => '1983-07-19', 'anniversary' => '2009-11-23', 'type' => 'vip', 'total_orders' => 777, 'total_spent' => 98765.43,
            'last_order_date' => '2001-02-03', 'review_prompt_counter' => 41, 'reviewed_at' => null,
        ]);
        // a member who may create, read and edit orders - but NOT read customers
        $this->clerk = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Order Clerk', 'email' => 'clerk@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $this->clerk->id, 'role' => 'employee',
            'permissions' => ['orders.create', 'orders.read', 'orders.update', 'products.read']]);
    }

    /** [user label => user] for the two kinds of reader. */
    private function readers(): array
    {
        return ['owner (customers.read)' => $this->owner, 'member without customers.read' => $this->clerk];
    }

    private function props(string $path): array
    {
        return json_decode(json_encode($this->get($this->s() . $path)->assertOk()->viewData('page')['props']), true);
    }

    /** The raw page HTML and the Inertia navigation (XHR) response of a page. */
    private function responses(string $path): array
    {
        $html = $this->get($this->s() . $path)->assertOk();
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) ($html->viewData('page')['version'] ?? ''), 'X-Requested-With' => 'XMLHttpRequest'];
        $xhr = $this->get($this->s() . $path, $headers)->assertOk(); // headers for this request only (withHeaders() would stick)
        $this->assertTrue((bool) $xhr->headers->get('X-Inertia'), "{$path}: an Inertia JSON response");

        return ['HTML' => $html->getContent(), 'Inertia JSON' => $xhr->getContent()];
    }

    private function assertNoSecrets(string $path, string $who): void
    {
        foreach ($this->responses($path) as $kind => $content) {
            $leaked = array_values(array_filter(self::SECRETS, fn ($s) => str_contains($content, $s)));
            $this->assertSame([], $leaked, "{$who}: {$path} {$kind} carries none of the customer's private values");
        }
    }

    // ------------------------------------------------------------------------------------------------ Order Show

    public function test_order_show_sends_exactly_the_five_customer_fields_it_uses_to_both_readers(): void
    {
        foreach ($this->readers() as $who => $user) {
            $this->actingAs($user);
            $customer = $this->props("/orders/{$this->order->id}")['order']['customer'];
            $keys = array_keys($customer);
            sort($keys);
            $this->assertSame(self::SHOW_FIELDS, $keys, "{$who}: exactly the five fields");
            $this->assertSame([$this->customer->id, 'Asha', $this->customer->fresh()->whatsapp, null, null],
                [$customer['id'], $customer['name'], $customer['whatsapp'], $customer['reviewed_at'], $customer['deleted_at']], "{$who}: their values");
            foreach (self::PRIVATE_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $customer, "{$who}: no {$key}");
            }
            $this->assertNoSecrets("/orders/{$this->order->id}", $who);
        }
    }

    public function test_order_show_still_carries_reviewed_at_for_the_review_reminder(): void
    {
        DB::table('customers')->where('id', $this->customer->id)->update(['reviewed_at' => '2026-11-01 10:00:00']);
        foreach ($this->readers() as $who => $user) {
            $this->actingAs($user);
            $this->assertNotNull($this->props("/orders/{$this->order->id}")['order']['customer']['reviewed_at'], "{$who}: reviewed_at hides the reminder");
        }
    }

    public function test_order_show_still_carries_deleted_at_name_and_whatsapp_for_a_deleted_customer(): void
    {
        $this->customer->delete();
        foreach ($this->readers() as $who => $user) {
            $this->actingAs($user);
            $customer = $this->props("/orders/{$this->order->id}")['order']['customer'];
            $this->assertNotNull($customer['deleted_at'], "{$who}: the Deleted customer badge");
            $this->assertSame('Asha', $customer['name']);
            $this->assertNoSecrets("/orders/{$this->order->id}", $who);
        }
    }

    // ------------------------------------------------------------------------------------------------ Order Edit

    public function test_order_edit_sends_no_customer_record_and_keeps_its_minimal_picker(): void
    {
        foreach ($this->readers() as $who => $user) {
            $this->actingAs($user);
            $props = $this->props("/orders/{$this->order->id}/edit");
            $this->assertArrayNotHasKey('customer', $props['order'], "{$who}: no customer relation on the edited order");
            $this->assertSame($this->customer->id, $props['order']['customer_id'], "{$who}: the selection stays (customer_id)");
            $picked = collect($props['customers'])->firstWhere('id', $this->customer->id);
            $this->assertSame(['id', 'name', 'whatsapp', 'deleted_at'], array_keys($picked), "{$who}: the picker's existing minimal fields");
            $this->assertSame('Asha', $picked['name']);
            $this->assertNoSecrets("/orders/{$this->order->id}/edit", $who);
        }
    }

    public function test_the_edit_picker_still_lists_the_orders_own_deleted_customer(): void
    {
        $this->customer->delete();
        $this->actingAs($this->clerk);
        $picked = collect($this->props("/orders/{$this->order->id}/edit")['customers'])->firstWhere('id', $this->customer->id);
        $this->assertNotNull($picked, 'C2: the order may keep its own deleted customer');
        $this->assertNotNull($picked['deleted_at']);
    }

    public function test_editing_and_saving_an_order_still_works_for_the_member_without_customers_read(): void
    {
        $this->actingAs($this->clerk);
        $this->put("{$this->s()}/orders/{$this->order->id}", $this->orderPayload([$this->line($this->shirt, 3)], ['notes' => 'edited by the clerk']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $order = $this->order->fresh();
        $this->assertSame(['edited by the clerk', (int) $this->customer->id, 298.5], [$order->notes, (int) $order->customer_id, (float) $order->total]);
    }

    // ------------------------------------------------------------------------------------------------ unchanged

    public function test_create_index_dashboard_and_the_invoice_pdf_are_unchanged(): void
    {
        foreach ($this->readers() as $who => $user) {
            $this->actingAs($user);
            $this->assertSame(['id', 'name', 'whatsapp'], array_keys(collect($this->props('/orders/create')['customers'])->firstWhere('id', $this->customer->id)), "{$who}: create picker");
            $this->assertSame(['id', 'name', 'whatsapp'], array_keys($this->props('/orders')['orders']['data'][0]['customer']), "{$who}: orders index");
            $this->assertSame(['id', 'name', 'whatsapp'], array_keys($this->props('/dashboard')['recentOrders'][0]['customer']), "{$who}: dashboard recent orders");
            $pdf = $this->get("{$this->s()}/orders/{$this->order->id}/invoice-pdf")->assertOk();
            $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('Content-Type'), "{$who}: the invoice PDF still renders");
        }
    }

    public function test_the_member_without_customers_read_still_gets_403_on_the_customer_pages(): void
    {
        $this->actingAs($this->clerk);
        $this->get("{$this->s()}/customers")->assertForbidden();
        $this->get("{$this->s()}/customers/{$this->customer->id}")->assertForbidden();
        $this->get("{$this->s()}/customers-export")->assertForbidden();
    }
}
