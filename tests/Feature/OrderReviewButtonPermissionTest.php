<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit follow-up (approved 2026-12-07): the order page's review reminder showed "Mark as reviewed" to every
 * user, though the route it calls (customers.toggle-reviewed) needs customers.update - a user without it got a 403 page.
 * The page now shows the button only with customers.update (checked on the rendered page by the SSR harness); the
 * reminder and its WhatsApp request stay for everyone who can open the order. The server check is unchanged: this test
 * shows the toggle is still refused without customers.update - whatever orders permissions the user has - and still
 * works with it, and that the page gets what the button depends on.
 */
class OrderReviewButtonPermissionTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private Customer $ravi;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->store->setSetting('google_review_link', 'https://g.page/r/test-review');
        $this->ravi = $this->customer('Ravi', '9833333333');
        $this->order = $this->placeOrder($this->ravi, 1, 'delivered');
    }

    /** R1 */
    public function test_the_order_page_gives_the_reminder_and_tells_the_page_whether_the_user_may_mark_reviewed(): void
    {
        foreach ([
            'orders.read only' => [['orders.read'], false],
            'orders read + update + delete' => [['orders.read', 'orders.update', 'orders.delete'], false],
            'orders.read + customers.update' => [['orders.read', 'customers.update'], true],
        ] as $who => [$permissions, $mayMark]) {
            $this->actingAs($this->member('employee', $permissions, str_replace([' ', '+', '.'], '-', $who) . '@test.local'));
            $props = $this->props($this->get(self::A . "/orders/{$this->order->id}")->assertOk());

            $this->assertSame('delivered', $props['order']['status']);
            $this->assertSame('https://g.page/r/test-review', $props['settings']['google_review_link']);
            $this->assertNull($props['order']['customer']['reviewed_at'], "{$who}: the reminder is shown");
            $this->assertSame($mayMark, in_array('customers.update', $props['auth']['currentStore']['permissions'], true), "{$who}: the button");
        }
    }

    /** R2: hiding the button is not the protection */
    public function test_marking_reviewed_without_customers_update_is_still_refused_by_the_server(): void
    {
        foreach ([['orders.read'], ['orders.read', 'orders.update', 'orders.delete', 'orders.create'], ['customers.read', 'customers.create', 'customers.delete']] as $i => $permissions) {
            $this->actingAs($this->member('employee', $permissions, "no-update-{$i}@test.local"));
            $this->post(self::A . "/customers/{$this->ravi->id}/toggle-reviewed")->assertForbidden();
            $this->assertNull($this->ravi->fresh()->reviewed_at, implode(',', $permissions) . ': unchanged');
        }
    }

    /** R3 */
    public function test_marking_reviewed_with_customers_update_works_from_the_order_page(): void
    {
        $this->actingAs($this->member('employee', ['orders.read', 'customers.update'], 'reviewer@test.local'));

        $this->from(self::A . "/orders/{$this->order->id}")
            ->post(self::A . "/customers/{$this->ravi->id}/toggle-reviewed")
            ->assertRedirect(self::A . "/orders/{$this->order->id}")->assertSessionHas('success', 'Marked Ravi as reviewed.');
        $this->assertNotNull($this->ravi->fresh()->reviewed_at);

        $props = $this->props($this->get(self::A . "/orders/{$this->order->id}")->assertOk());
        $this->assertNotNull($props['order']['customer']['reviewed_at'], 'the reminder disappears once reviewed');

        // Customers review FA-L8 (R3 change approved 2026-12-10): unmarking is an explicit request - a second empty request
        // no longer toggles the mark off
        $this->actingAs($this->member('employee', null, 'emp@test.local')); // the employee role includes customers.update
        $this->post(self::A . "/customers/{$this->ravi->id}/toggle-reviewed", ['reviewed' => false])->assertRedirect();
        $this->assertNull($this->ravi->fresh()->reviewed_at, 'unmarked');
    }
}
