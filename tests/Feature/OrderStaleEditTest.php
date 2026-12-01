<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit M3: a page opened before someone else changed the order must not silently overwrite the newer status,
 * payment or anything else (user decision 2026-11-27: the Edit form AND the order page's status / payment dropdowns).
 * Both pages carry the order's version (a fingerprint of everything a person can change on it - not updated_at or
 * invoice_sent, so sending the invoice never makes a page stale). A save from a page whose version no longer matches is
 * refused before anything is written, with a "reload the page" message; normal editing is unchanged.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class OrderStaleEditTest extends TestCase
{
    use StockLedgerFixtures;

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

    /** The version a page opened now would carry. */
    private function versionOn(string $page, Order $order): string
    {
        $uri = $page === 'edit' ? "{$this->s()}/orders/{$order->id}/edit" : "{$this->s()}/orders/{$order->id}";
        return $this->props($this->get($uri)->assertOk())['orderVersion'];
    }

    /** What the Edit form submits for the order as it is now (its lines, status and payment as saved), with overrides. */
    private function editPayload(Order $order, array $over = []): array
    {
        $o = $order->fresh('items');
        return $over + $this->orderPayload($o->items->sortBy('id')->values()->map(fn ($i) => ['product_id' => $i->product_id, 'variant_id' => $i->variant_id,
            'qty' => $i->qty, 'unit_price' => (float) $i->unit_price, 'line_discount_type' => $i->line_discount_type, 'line_discount_value' => (float) $i->line_discount_value])->all(), [
            'status' => $o->status, 'payment_status' => $o->payment_status, 'payment_method' => $o->payment_method, 'notes' => $o->notes,
            'discount_type' => $o->discount_type, 'discount_value' => (float) $o->discount_value, 'shipping_cost' => (float) $o->shipping_cost,
            'coupon_code' => $o->coupon_code ?? '']);
    }

    /** What the order page's dropdowns submit: the shown status / payment / notes plus the one changed field. */
    private function quickFromPage(Order $shown, array $change, ?string $version): TestResponse
    {
        return $this->patch("{$this->s()}/orders/{$shown->id}/quick", $change + ['status' => $shown->status, 'payment_status' => $shown->payment_status,
            'payment_method' => $shown->payment_method, 'notes' => $shown->notes] + ($version !== null ? ['order_version' => $version] : []));
    }

    /** The field errors of the last refusal (first message per field, as the page shows them). */
    private function fieldErrors(): array
    {
        $bag = session('errors');
        $messages = is_object($bag) ? $bag->getBag('default')->toArray() : ($bag['default']['messages'] ?? []);

        return collect($messages)->map(fn ($m) => $m[0])->all();
    }

    private function state(Order $order): array
    {
        $o = $order->fresh();
        return [$o->status, $o->payment_status, $o->payment_method, $o->notes, (int) $this->shirt->fresh()->stock_qty];
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['orders', 'order_items', 'products', 'product_variants', 'stock_movements', 'customers', 'coupon_issuances'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return $out;
    }

    private function assertStaleRefused(callable $send, string $label): void
    {
        $before = $this->snapshot();
        $send()->assertRedirect();
        $this->assertSame(self::STALE, session('error'), "{$label}: the reason in the top banner");
        $this->assertSame($before, $this->snapshot(), "{$label}: nothing written - the newer status, payment and stock stay");
    }

    private function confirmedPending(): Order
    {
        return $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed', 'payment_status' => 'pending', 'payment_method' => 'cash']);
    }

    // ------------------------------------------------------------------ the version

    public function test_the_edit_page_and_the_order_page_carry_the_orders_version(): void
    {
        $order = $this->confirmedPending();
        $edit = $this->versionOn('edit', $order);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $edit);
        $this->assertSame($edit, $this->versionOn('show', $order), 'both pages, the same version');

        $this->post("{$this->s()}/orders/{$order->id}/send-invoice")->assertRedirect();
        $this->assertSame($edit, $this->versionOn('edit', $order), 'sending the invoice does not change it');

        $this->quickFromPage($order->fresh(), ['payment_status' => 'paid'], $edit)->assertSessionHasNoErrors();
        $this->assertNotSame($edit, $this->versionOn('edit', $order), 'a status / payment change does');
    }

    // ------------------------------------------------------------------ a stale Edit form

    public function test_a_stale_edit_form_does_not_overwrite_a_newer_status_change(): void
    {
        $order = $this->confirmedPending();
        // A opens Edit (confirmed, pending)
        $aVersion = $this->versionOn('edit', $order);
        $aForm = $this->editPayload($order, ['notes' => 'A: gift wrap']);
        // B marks it delivered and paid on the order page
        $this->quickFromPage($order->fresh(), ['status' => 'delivered', 'payment_status' => 'paid'], $this->versionOn('show', $order))->assertSessionHasNoErrors();
        $this->assertSame(['delivered', 'paid', 'cash', null, 48], $this->state($order));

        // A saves the old form: refused - it would have put the order back to confirmed / pending and the stock back
        $this->assertStaleRefused(fn () => $this->put("{$this->s()}/orders/{$order->id}", $aForm + ['order_version' => $aVersion]), 'stale edit vs newer status');
        $this->assertSame(['order_version' => self::STALE], $this->fieldErrors());
        $this->assertSame(['delivered', 'paid', 'cash', null, 48], $this->state($order));
    }

    public function test_a_stale_edit_form_does_not_overwrite_a_newer_payment_change(): void
    {
        $order = $this->confirmedPending();
        $aVersion = $this->versionOn('edit', $order);
        $aForm = $this->editPayload($order, ['notes' => 'A: call before delivery']);
        // B records the payment only
        $this->quickFromPage($order->fresh(), ['payment_status' => 'paid', 'payment_method' => 'upi'], $this->versionOn('show', $order))->assertSessionHasNoErrors();

        $this->assertStaleRefused(fn () => $this->put("{$this->s()}/orders/{$order->id}", $aForm + ['order_version' => $aVersion]), 'stale edit vs newer payment');
        $this->assertSame(['confirmed', 'paid', 'upi', null, 50], $this->state($order));
    }

    public function test_a_stale_edit_form_does_not_overwrite_another_edit(): void
    {
        $order = $this->confirmedPending();
        $aVersion = $this->versionOn('edit', $order);
        $aForm = $this->editPayload($order, ['notes' => 'A']);
        // B saves an edit first (another quantity)
        $bForm = $this->editPayload($order, ['notes' => 'B']);
        $bForm['items'][0]['qty'] = 3;
        $this->put("{$this->s()}/orders/{$order->id}", $bForm + ['order_version' => $this->versionOn('edit', $order)])->assertSessionHasNoErrors();

        $this->assertStaleRefused(fn () => $this->put("{$this->s()}/orders/{$order->id}", $aForm + ['order_version' => $aVersion]), 'stale edit vs another edit');
        $this->assertSame([3, 'B'], [(int) $order->fresh()->items()->sole()->qty, $order->fresh()->notes]);
    }

    /**
     * M3 review Finding 1: the Edit page's version must describe the lines the page SHOWS. Another user's lines-only edit
     * (same totals) committed while the Edit page is being built - after its lines are loaded, before its version is made -
     * must leave that page stale, not carrying the new version with the old lines.
     */
    public function test_an_edit_page_built_while_another_user_changes_only_its_lines_is_stale(): void
    {
        $order = $this->confirmedPending();
        $orderId = $order->id;
        $headerBefore = collect((array) DB::table('orders')->find($orderId))->except('updated_at')->all();

        // The moment the Edit page has loaded the order's lines, another user's edit is committed: the shirt line is
        // replaced by a cap line at the same quantity and price, so the order's totals and every other field stay the same.
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $orderId) {
            if (!$changed && str_contains($query->sql, 'from "order_items" where "order_items"."order_id" in')) {
                $changed = true;
                $row = (array) DB::table('order_items')->where('order_id', $orderId)->sole();
                DB::table('order_items')->where('order_id', $orderId)->delete();
                unset($row['id']);
                DB::table('order_items')->insert(['product_id' => $this->cap->id] + $row);
            }
        });
        $page = $this->props($this->get("{$this->s()}/orders/{$order->id}/edit")->assertOk());
        $this->assertTrue($changed, 'the other user\'s edit happened while the Edit page was being built');
        $this->assertSame($headerBefore, collect((array) DB::table('orders')->find($orderId))->except('updated_at')->all(), 'totals unchanged');

        // The page shows the original (shirt) line, and its version is NOT the current one: the page is recognised as stale
        $this->assertSame([$this->shirt->id], array_column($page['order']['items'], 'product_id'));
        $this->assertNotSame($this->versionOn('edit', $order), $page['orderVersion']);

        // Saving the form as shown is refused, with nothing written: the other user's cap line stays
        $shown = $page['order'];
        $form = $this->orderPayload(array_map(fn ($i) => ['product_id' => $i['product_id'], 'variant_id' => $i['variant_id'], 'qty' => $i['qty'],
            'unit_price' => (float) $i['unit_price'], 'line_discount_type' => $i['line_discount_type'], 'line_discount_value' => (float) $i['line_discount_value']],
            $shown['items']), ['status' => $shown['status'], 'payment_status' => $shown['payment_status'], 'payment_method' => $shown['payment_method'],
            'notes' => 'A: saved from the stale page', 'order_version' => $page['orderVersion']]);
        $this->assertStaleRefused(fn () => $this->put("{$this->s()}/orders/{$order->id}", $form), 'edit page built during a lines-only change');
        $this->assertSame([$this->cap->id, null], [(int) $order->fresh()->items()->sole()->product_id, $order->fresh()->notes]);
    }

    // ------------------------------------------------------------------ a stale order page

    public function test_a_stale_order_page_does_not_overwrite_a_newer_change(): void
    {
        $order = $this->confirmedPending();
        // A opens the order page (confirmed, pending)
        $aShown = $order->fresh();
        $aVersion = $this->versionOn('show', $order);
        // B saves the Edit form: delivered and paid
        $this->put("{$this->s()}/orders/{$order->id}", $this->editPayload($order, ['status' => 'delivered', 'payment_status' => 'paid'])
            + ['order_version' => $this->versionOn('edit', $order)])->assertSessionHasNoErrors();
        $this->assertSame(['delivered', 'paid', 'cash', null, 48], $this->state($order));

        // A changes the payment on the old page: it would also have sent the old status (confirmed) - refused
        $this->assertStaleRefused(fn () => $this->quickFromPage($aShown, ['payment_status' => 'partial'], $aVersion), 'stale page payment change');
        // A changes the status on the old page: it would also have sent the old payment (pending) - refused
        $this->assertStaleRefused(fn () => $this->quickFromPage($aShown, ['status' => 'cancelled'], $aVersion), 'stale page status change');
        $this->assertSame(['delivered', 'paid', 'cash', null, 48], $this->state($order));
    }

    // ------------------------------------------------------------------ normal work is unchanged

    public function test_normal_editing_and_status_changes_still_work(): void
    {
        $order = $this->confirmedPending();
        $this->put("{$this->s()}/orders/{$order->id}", $this->editPayload($order, ['notes' => 'first']) + ['order_version' => $this->versionOn('edit', $order)])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->put("{$this->s()}/orders/{$order->id}", $this->editPayload($order, ['notes' => 'second']) + ['order_version' => $this->versionOn('edit', $order)])
            ->assertSessionHasNoErrors();
        $this->quickFromPage($order->fresh(), ['status' => 'delivered'], $this->versionOn('show', $order))->assertSessionHasNoErrors();
        $this->quickFromPage($order->fresh(), ['payment_status' => 'paid'], $this->versionOn('show', $order))->assertSessionHasNoErrors();
        $this->assertSame(['delivered', 'paid', 'cash', 'second', 48], $this->state($order));
    }

    public function test_reloading_after_a_refusal_lets_the_user_save(): void
    {
        $order = $this->confirmedPending();
        $aVersion = $this->versionOn('edit', $order);
        $aForm = $this->editPayload($order, ['notes' => 'A']);
        $this->quickFromPage($order->fresh(), ['payment_status' => 'paid'], $this->versionOn('show', $order))->assertSessionHasNoErrors();
        $this->put("{$this->s()}/orders/{$order->id}", $aForm + ['order_version' => $aVersion])->assertRedirect();
        $this->assertSame(self::STALE, session('error'));

        // reloaded: the form shows the newer payment and carries the new version
        $this->put("{$this->s()}/orders/{$order->id}", $this->editPayload($order, ['notes' => 'A']) + ['order_version' => $this->versionOn('edit', $order)])
            ->assertSessionHasNoErrors();
        $this->assertSame(['confirmed', 'paid', 'cash', 'A', 50], $this->state($order));
    }

    public function test_sending_the_invoice_does_not_make_an_open_page_stale(): void
    {
        $order = $this->confirmedPending();
        $aVersion = $this->versionOn('edit', $order);
        $this->post("{$this->s()}/orders/{$order->id}/send-invoice")->assertRedirect();
        $this->put("{$this->s()}/orders/{$order->id}", $this->editPayload($order, ['notes' => 'after the invoice']) + ['order_version' => $aVersion])
            ->assertSessionHasNoErrors();
        $this->assertSame('after the invoice', $order->fresh()->notes);
    }

    public function test_a_request_without_a_version_is_saved_as_before(): void
    {
        // e.g. a page opened before this change was deployed: nothing to compare, saved exactly as before
        $order = $this->confirmedPending();
        $this->put("{$this->s()}/orders/{$order->id}", $this->editPayload($order, ['notes' => 'no version']))->assertSessionHasNoErrors();
        $this->quickFromPage($order->fresh(), ['payment_status' => 'paid'], null)->assertSessionHasNoErrors();
        $this->assertSame(['confirmed', 'paid', 'cash', 'no version', 50], $this->state($order));
    }
}
