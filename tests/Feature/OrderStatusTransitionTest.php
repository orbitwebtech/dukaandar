<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use App\Models\StockMovement;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit M5 (Option A, user decisions 2026-11-30): two changes of status are refused - Delivered -> Draft and
 * Cancelled -> Delivered - on the order page's status dropdown AND on the Edit form; every other change works as before
 * (undo a delivery: Delivered -> Confirmed; reactivate: Cancelled -> Draft / Confirmed, M1's coupon take-back). A refused
 * change writes nothing. The rule is checked against the status as it is under the order's row lock, after the M3
 * stale-page check. The pages get the statuses the order can change to (the others are shown greyed out).
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class OrderStatusTransitionTest extends TestCase
{
    use StockLedgerFixtures;

    private const STATUSES = ['draft', 'confirmed', 'delivered', 'cancelled'];

    private const BLOCKED = [
        'delivered' => ['draft' => "A delivered order can't be moved back to Draft. To undo the delivery, change it to Confirmed (its stock is put back) or cancel it."],
        'cancelled' => ['delivered' => "A cancelled order can't be marked as Delivered directly. Change it to Confirmed first (this takes its coupon back, if it had one), then mark it as Delivered."],
    ];

    private const STALE = 'This order was changed by someone else after you opened this page (for example its status or payment). '
        . 'Nothing was saved. Reload the page to see the latest version, then try again.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function orderIn(string $status, array $over = []): Order
    {
        return $this->createOrder([$this->line($this->shirt, 1)], $over + ['status' => $status, 'payment_status' => 'pending', 'payment_method' => 'cash']);
    }

    /** The order page's status dropdown: the new status, with the payment and notes the page shows. */
    private function quickTo(Order $order, string $to, array $extra = []): TestResponse
    {
        $o = $order->fresh();
        return $this->patch("{$this->s()}/orders/{$order->id}/quick",
            $extra + ['status' => $to, 'payment_status' => $o->payment_status, 'payment_method' => $o->payment_method, 'notes' => $o->notes]);
    }

    /** The Edit form saved as it was opened, with overrides (e.g. a new status). */
    private function editTo(Order $order, array $over): TestResponse
    {
        $o = $order->fresh('items');
        $payload = $over + $this->orderPayload($o->items->sortBy('id')->values()->map(fn ($i) => ['product_id' => $i->product_id, 'variant_id' => $i->variant_id,
            'qty' => $i->qty, 'unit_price' => (float) $i->unit_price])->all(), [
            'status' => $o->status, 'payment_status' => $o->payment_status, 'payment_method' => $o->payment_method, 'notes' => $o->notes,
            'coupon_code' => $o->coupon_code ?? '', 'discount_type' => $o->discount_type, 'discount_value' => (float) $o->discount_value]);

        return $this->put("{$this->s()}/orders/{$order->id}", $payload);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['orders', 'order_items', 'products', 'product_variants', 'stock_movements', 'customers', 'coupons', 'coupon_issuances'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return $out;
    }

    private function fieldErrors(): array
    {
        $bag = session('errors');
        $messages = $bag === null ? [] : (is_object($bag) ? $bag->getBag('default')->toArray() : ($bag['default']['messages'] ?? []));

        return collect($messages)->map(fn ($m) => $m[0])->all();
    }

    private function assertRefused(callable $send, string $message, string $label): void
    {
        $before = $this->snapshot();
        $send()->assertRedirect();
        $this->assertSame($message, session('error'), "{$label}: the reason in the top banner");
        $this->assertSame($message, $this->fieldErrors()['status'] ?? null, "{$label}: the status error");
        $this->assertSame($before, $this->snapshot(), "{$label}: nothing written");
    }

    // ------------------------------------------------------------------ the rules, on both paths

    public function test_on_the_order_page_only_delivered_to_draft_and_cancelled_to_delivered_are_refused(): void
    {
        foreach (self::STATUSES as $from) {
            foreach (self::STATUSES as $to) {
                if ($from === $to) {
                    continue;
                }
                $order = $this->orderIn($from);
                $blocked = self::BLOCKED[$from][$to] ?? null;
                if ($blocked !== null) {
                    $this->assertRefused(fn () => $this->quickTo($order, $to), $blocked, "order page {$from} -> {$to}");
                    $this->assertSame($from, $order->fresh()->status);
                } else {
                    $this->quickTo($order, $to)->assertSessionHasNoErrors()->assertSessionHas('success');
                    $this->assertSame($to, $order->fresh()->status, "order page {$from} -> {$to} is allowed");
                }
            }
        }
    }

    public function test_on_the_edit_form_only_delivered_to_draft_and_cancelled_to_delivered_are_refused(): void
    {
        foreach (self::STATUSES as $from) {
            foreach (self::STATUSES as $to) {
                if ($from === $to) {
                    continue;
                }
                $order = $this->orderIn($from);
                $blocked = self::BLOCKED[$from][$to] ?? null;
                if ($blocked !== null) {
                    $this->assertRefused(fn () => $this->editTo($order, ['status' => $to, 'notes' => 'edited']), $blocked, "edit form {$from} -> {$to}");
                    $this->assertSame([$from, null], [$order->fresh()->status, $order->fresh()->notes]);
                } else {
                    $this->editTo($order, ['status' => $to, 'notes' => 'edited'])->assertSessionHasNoErrors()->assertSessionHas('success');
                    $this->assertSame([$to, 'edited'], [$order->fresh()->status, $order->fresh()->notes], "edit form {$from} -> {$to} is allowed");
                }
            }
        }
    }

    public function test_saving_without_changing_the_status_always_works(): void
    {
        $cancelled = $this->orderIn('cancelled');
        $this->quickTo($cancelled, 'cancelled', ['payment_status' => 'paid'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'paid'], [$cancelled->fresh()->status, $cancelled->fresh()->payment_status]);

        $delivered = $this->orderIn('delivered');
        $this->editTo($delivered, ['notes' => 'gift wrap'])->assertSessionHasNoErrors();
        $this->assertSame(['delivered', 'gift wrap'], [$delivered->fresh()->status, $delivered->fresh()->notes]);
    }

    // ------------------------------------------------------------------ what the allowed changes do is unchanged

    public function test_the_allowed_changes_keep_their_stock_coupon_and_customer_effects(): void
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Ten off', 'code' => 'PCT10', 'discount_type' => 'percent',
            'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        $copy = CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $coupon->increment('times_issued');
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed', 'payment_status' => 'pending',
            'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10]);
        $state = fn () => [$order->fresh()->status, (int) $this->shirt->fresh()->stock_qty, $copy->fresh()->used_order_id, (int) $this->customer->fresh()->total_orders];
        $this->assertSame(['confirmed', 50, $order->id, 1], $state());

        $this->quickTo($order, 'cancelled')->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 50, null, 0], $state(), 'cancel: coupon released, no longer counted');

        $this->assertRefused(fn () => $this->quickTo($order, 'delivered'), self::BLOCKED['cancelled']['delivered'], 'cancelled -> delivered');

        $this->quickTo($order, 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame(['confirmed', 50, $order->id, 1], $state(), 'reactivated: coupon taken back (M1), counted again');

        $this->quickTo($order, 'delivered')->assertSessionHasNoErrors();
        $this->assertSame(['delivered', 48, $order->id, 1], $state(), 'delivered in a second step: stock taken');

        $this->assertRefused(fn () => $this->quickTo($order, 'draft'), self::BLOCKED['delivered']['draft'], 'delivered -> draft');

        $this->quickTo($order, 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame(['confirmed', 50, $order->id, 1], $state(), 'undo delivery: stock back');

        $this->quickTo($order, 'delivered')->assertSessionHasNoErrors();
        $this->quickTo($order, 'cancelled')->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 50, null, 0], $state(), 'delivered -> cancelled: stock back, coupon released');

        $this->assertSame(['sale', 'sale_reversal', 'sale', 'sale_reversal'],
            StockMovement::where('order_id', $order->id)->orderBy('id')->pluck('type')->all(), 'stock history as before');
    }

    // ------------------------------------------------------------------ checked under the lock, after the M3 check

    public function test_the_rule_is_checked_against_the_status_under_the_lock(): void
    {
        $order = $this->orderIn('confirmed');
        // another request cancels the order right after this one has loaded it (before its lock): this request (an older
        // page that sends no version) asks for Delivered - Cancelled -> Delivered, refused
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $order) {
            if (!$changed && str_contains($query->sql, 'from "orders"') && str_contains($query->sql, '"orders"."store_id" is not null')) {
                $changed = true;
                DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']);
            }
        });

        $expected = $this->snapshot();
        $expected['orders'][0]['status'] = 'cancelled'; // the other request's change - and nothing else

        $this->patch("{$this->s()}/orders/{$order->id}/quick", ['status' => 'delivered', 'payment_status' => 'pending', 'payment_method' => 'cash'])->assertRedirect();

        $this->assertTrue($changed);
        $this->assertSame(self::BLOCKED['cancelled']['delivered'], session('error'));
        $this->assertSame(self::BLOCKED['cancelled']['delivered'], $this->fieldErrors()['status'] ?? null);
        $this->assertSame($expected, $this->snapshot(), 'this request wrote nothing: no stock taken, still cancelled');
    }

    public function test_a_stale_page_gets_the_stale_message_first(): void
    {
        $order = $this->orderIn('delivered');
        $version = $this->props($this->get("{$this->s()}/orders/{$order->id}")->assertOk())['orderVersion'];
        $this->quickTo($order, 'delivered', ['payment_status' => 'paid', 'order_version' => $version])->assertSessionHasNoErrors(); // someone records the payment

        $before = $this->snapshot();
        $this->quickTo($order, 'draft', ['payment_status' => 'pending', 'order_version' => $version])->assertRedirect();
        $this->assertSame(self::STALE, session('error'));
        $this->assertSame($before, $this->snapshot());
    }

    // ------------------------------------------------------------------ the pages

    public function test_the_order_page_and_the_edit_form_get_the_statuses_the_order_can_change_to(): void
    {
        $expected = [
            'draft' => ['draft', 'confirmed', 'delivered', 'cancelled'],
            'confirmed' => ['draft', 'confirmed', 'delivered', 'cancelled'],
            'delivered' => ['confirmed', 'delivered', 'cancelled'],
            'cancelled' => ['draft', 'confirmed', 'cancelled'],
        ];
        foreach ($expected as $status => $allowed) {
            $order = $this->orderIn($status);
            $this->assertSame($allowed, $this->props($this->get("{$this->s()}/orders/{$order->id}")->assertOk())['allowedStatuses'], "order page, {$status}");
            $this->assertSame($allowed, $this->props($this->get("{$this->s()}/orders/{$order->id}/edit")->assertOk())['allowedStatuses'], "edit form, {$status}");
        }
        $this->assertArrayNotHasKey('allowedStatuses', $this->props($this->get("{$this->s()}/orders/create")->assertOk()), 'a new order: every status, as before');
    }

    // ------------------------------------------------------------------ permissions unchanged

    public function test_changing_the_status_still_needs_orders_update(): void
    {
        $order = $this->orderIn('confirmed');
        $member = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Reader', 'email' => 'reader@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $member->id, 'role' => 'employee', 'permissions' => ['orders.read']]);

        $this->actingAs($member);
        $this->quickTo($order, 'delivered')->assertForbidden();
        $this->assertSame('confirmed', $order->fresh()->status);
    }
}
