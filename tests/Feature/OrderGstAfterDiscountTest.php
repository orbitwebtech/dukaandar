<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use App\Models\Product;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit H2: GST is charged on the amount AFTER the order discount or coupon (user decision 2026-11-27).
 * The order discount is shared across the lines in proportion to each line's amount (after its own line discount); each
 * line's GST is its rate on what remains of it. "Prices exclude tax": GST is added on the discounted amount. "Prices
 * include tax": the grand total is unchanged, the GST taken out of it is smaller. Shipping stays untaxed. Orders without
 * an order discount are unchanged. Create, edit (an existing order switches to the rule when saved), Duplicate and the
 * invoice all use / show the same figures. Every expected amount below is worked out by hand in its comment.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class OrderGstAfterDiscountTest extends TestCase
{
    use StockLedgerFixtures;

    private Product $g18;   // GST 18 %, ₹1,000
    private Product $g5;    // GST 5 %, ₹500
    private Product $g0;    // no GST, ₹200

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->store->setSetting('prices_include_tax', '0');
        $this->g18 = $this->product(['name' => 'Silk Saree 18', 'sku' => 'G18', 'tax_rate' => 18, 'selling_price' => 1000, 'stock_qty' => 100]);
        $this->g5 = $this->product(['name' => 'Cotton Kurta 5', 'sku' => 'G5', 'tax_rate' => 5, 'selling_price' => 500, 'stock_qty' => 100]);
        $this->g0 = $this->product(['name' => 'Gift Box 0', 'sku' => 'G0', 'tax_rate' => 0, 'selling_price' => 200, 'stock_qty' => 100]);
    }

    // ------------------------------------------------------------------ helpers

    private function order(array $items, array $over = []): Order
    {
        return $this->createOrder($items, $over + ['status' => 'confirmed']);
    }

    /** [subtotal, discount_amount, tax_total, shipping_cost, total] as saved. */
    private function totals(Order $order): array
    {
        $o = $order->fresh();
        return [$o->subtotal, $o->discount_amount, $o->tax_total, $o->shipping_cost, $o->total];
    }

    private function lineGst(Order $order): array
    {
        return $order->items()->orderBy('id')->pluck('tax_amount')->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all();
    }

    private function coupon(string $code, string $type, float $value): Coupon
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $type,
            'discount_value' => $value, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $coupon->increment('times_issued');
        return $coupon;
    }

    /** The edit form's payload for a saved order (its lines as saved), with overrides. */
    private function editPayload(Order $order, array $over = []): array
    {
        $o = $order->fresh('items');
        return $over + $this->orderPayload($o->items->sortBy('id')->values()->map(fn ($i) => ['product_id' => $i->product_id, 'variant_id' => $i->variant_id,
            'qty' => $i->qty, 'unit_price' => (float) $i->unit_price, 'line_discount_type' => $i->line_discount_type, 'line_discount_value' => (float) $i->line_discount_value])->all(), [
            'status' => $o->status, 'discount_type' => $o->discount_type, 'discount_value' => (float) $o->discount_value,
            'shipping_cost' => (float) $o->shipping_cost, 'coupon_code' => $o->coupon_code ?? '']);
    }

    // ------------------------------------------------------------------ no discount: unchanged

    public function test_an_order_without_a_discount_is_unchanged(): void
    {
        // exclusive: 1,000 + 18 % = 180 GST, total 1,180
        $this->assertSame(['1000.00', '0.00', '180.00', '0.00', '1180.00'], $this->totals($this->order([$this->line($this->g18, 1)])));

        // inclusive: 1,180 includes 1,180 x 18 / 118 = 180 GST, total 1,180
        $this->store->setSetting('prices_include_tax', '1');
        $o = $this->order([['unit_price' => 1180] + $this->line($this->g18, 1)]);
        $this->assertSame(['1180.00', '0.00', '180.00', '0.00', '1180.00'], $this->totals($o));
    }

    // ------------------------------------------------------------------ order discount

    public function test_a_flat_order_discount_reduces_the_amount_gst_is_charged_on(): void
    {
        // 1,000 - 100 = 900 taxable; GST 18 % of 900 = 162; total 900 + 162 = 1,062 (was GST 180, total 1,080)
        $o = $this->order([$this->line($this->g18, 1)], ['discount_type' => 'flat', 'discount_value' => 100]);
        $this->assertSame(['1000.00', '100.00', '162.00', '0.00', '1062.00'], $this->totals($o));
        $this->assertSame(['162.00'], $this->lineGst($o));
    }

    public function test_a_percent_order_discount_is_shared_across_lines_with_different_rates(): void
    {
        // subtotal 1,000 + 500 + 200 = 1,700; 10 % = 170, shared 100 / 50 / 20 by line amount
        // GST: 18 % of 900 = 162.00; 5 % of 450 = 22.50; 0 % of 180 = 0; total GST 184.50
        // total 1,700 - 170 + 184.50 = 1,714.50 (was GST 205, total 1,735)
        $o = $this->order([$this->line($this->g18, 1), $this->line($this->g5, 1), $this->line($this->g0, 1)], ['discount_type' => 'percent', 'discount_value' => 10]);
        $this->assertSame(['1700.00', '170.00', '184.50', '0.00', '1714.50'], $this->totals($o));
        $this->assertSame(['162.00', '22.50', '0.00'], $this->lineGst($o));
    }

    public function test_line_discounts_and_an_order_discount_together(): void
    {
        // 1,000 less 10 % line discount = 900; 500 = 500; subtotal 1,400; flat order discount 140 shared 90 / 50
        // GST: 18 % of 810 = 145.80; 5 % of 450 = 22.50; total GST 168.30; total 1,400 - 140 + 168.30 = 1,428.30
        $o = $this->order([['line_discount_type' => 'percent', 'line_discount_value' => 10] + $this->line($this->g18, 1), $this->line($this->g5, 1)],
            ['discount_type' => 'flat', 'discount_value' => 140]);
        $this->assertSame(['1400.00', '140.00', '168.30', '0.00', '1428.30'], $this->totals($o));
        $this->assertSame(['145.80', '22.50'], $this->lineGst($o));
    }

    public function test_a_full_discount_leaves_no_gst_and_shipping_stays_untaxed(): void
    {
        // 100 % off: nothing left to tax; total = shipping 40 only (was GST 180, total 220)
        $o = $this->order([$this->line($this->g18, 1)], ['discount_type' => 'percent', 'discount_value' => 100, 'shipping_cost' => 40]);
        $this->assertSame(['1000.00', '1000.00', '0.00', '40.00', '40.00'], $this->totals($o));

        // shipping is added after GST and is not taxed: 900 + 162 + 50 = 1,112
        $o = $this->order([$this->line($this->g18, 1)], ['discount_type' => 'flat', 'discount_value' => 100, 'shipping_cost' => 50]);
        $this->assertSame(['1000.00', '100.00', '162.00', '50.00', '1112.00'], $this->totals($o));
    }

    public function test_prices_including_gst_keep_the_total_and_take_less_gst_out_of_it(): void
    {
        // inclusive 1,180 less 118 = 1,062 paid; GST inside it 1,062 x 18 / 118 = 162 (was 180); total stays 1,062
        $this->store->setSetting('prices_include_tax', '1');
        $o = $this->order([['unit_price' => 1180] + $this->line($this->g18, 1)], ['discount_type' => 'flat', 'discount_value' => 118]);
        $this->assertSame(['1180.00', '118.00', '162.00', '0.00', '1062.00'], $this->totals($o));
        $this->assertSame(['162.00'], $this->lineGst($o));
    }

    public function test_rounding_follows_the_saved_columns(): void
    {
        // 3 x 33.33 = 99.99 at 18 %; 7 % off = 6.9993 (unrounded, as the total uses it); taxable 92.9907
        // GST 16.738326 -> 16.74; total 99.99 - 6.9993 + 16.738326 = 109.729026 -> 109.73 (was GST 18.00, total 110.99)
        $p = $this->product(['name' => 'Ribbon', 'sku' => 'RIB', 'tax_rate' => 18, 'selling_price' => 33.33, 'stock_qty' => 100]);
        $o = $this->order([$this->line($p, 3)], ['discount_type' => 'percent', 'discount_value' => 7]);
        $this->assertSame(['99.99', '7.00', '16.74', '0.00', '109.73'], $this->totals($o));
    }

    // ------------------------------------------------------------------ coupons

    public function test_a_coupon_discount_reduces_the_amount_gst_is_charged_on(): void
    {
        // flat 300 coupon on 1,000 (18 %) + 500 (5 %): shared 200 / 100; GST 144 + 20 = 164; total 1,500 - 300 + 164 = 1,364
        $this->coupon('FLAT300', 'flat', 300);
        $o = $this->order([$this->line($this->g18, 1), $this->line($this->g5, 1)], ['coupon_code' => 'FLAT300']);
        $this->assertSame(['1500.00', '300.00', '164.00', '0.00', '1364.00'], $this->totals($o));
        $this->assertSame(['144.00', '20.00'], $this->lineGst($o));

        // 20 % coupon on the same lines: the same 300 off, the same GST
        $this->coupon('PCT20', 'percent', 20);
        $o = $this->order([$this->line($this->g18, 1), $this->line($this->g5, 1)], ['coupon_code' => 'PCT20']);
        $this->assertSame(['1500.00', '300.00', '164.00', '0.00', '1364.00'], $this->totals($o));
    }

    // ------------------------------------------------------------------ edit, existing orders, duplicate, invoice

    public function test_editing_an_order_uses_the_rule(): void
    {
        $o = $this->order([$this->line($this->g18, 1)]);
        $this->assertSame(['1000.00', '0.00', '180.00', '0.00', '1180.00'], $this->totals($o));

        // a discount added while editing: 900 taxable, GST 162, total 1,062
        $this->put($this->s() . "/orders/{$o->id}", $this->editPayload($o, ['discount_type' => 'flat', 'discount_value' => 100]))->assertSessionHasNoErrors();
        $this->assertSame(['1000.00', '100.00', '162.00', '0.00', '1062.00'], $this->totals($o));
        $this->assertSame(['162.00'], $this->lineGst($o));
    }

    public function test_a_kept_coupon_through_an_edit_uses_the_rule(): void
    {
        // 20 % coupon on 1 x 1,000: 200 off, GST 18 % of 800 = 144, total 944
        $this->coupon('KEEP20', 'percent', 20);
        $o = $this->order([$this->line($this->g18, 1)], ['coupon_code' => 'KEEP20']);
        $this->assertSame(['1000.00', '200.00', '144.00', '0.00', '944.00'], $this->totals($o));

        // edited to 2 units, coupon kept (N10): 400 off 2,000, GST 18 % of 1,600 = 288, total 1,888
        $payload = $this->editPayload($o);
        $payload['items'][0]['qty'] = 2;
        $this->put($this->s() . "/orders/{$o->id}", $payload)->assertSessionHasNoErrors();
        $this->assertSame(['2000.00', '400.00', '288.00', '0.00', '1888.00'], $this->totals($o));
    }

    public function test_an_existing_order_keeps_its_saved_totals_until_it_is_edited_and_saved(): void
    {
        // an order saved under the old rule (GST on the full 1,000): written directly, as it is in the database today
        $o = $this->order([$this->line($this->g18, 1)], ['discount_type' => 'flat', 'discount_value' => 100]);
        $o->forceFill(['tax_total' => 180, 'total' => 1080])->saveQuietly();
        $o->items()->update(['tax_amount' => 180]);

        // viewing it changes nothing
        $this->get($this->s() . "/orders/{$o->id}")->assertOk();
        $this->assertSame(['1000.00', '100.00', '180.00', '0.00', '1080.00'], $this->totals($o), 'not recalculated by viewing');

        // saving an edit (nothing changed on the form) applies the rule: GST 162, total 1,062
        $this->put($this->s() . "/orders/{$o->id}", $this->editPayload($o))->assertSessionHasNoErrors();
        $this->assertSame(['1000.00', '100.00', '162.00', '0.00', '1062.00'], $this->totals($o));
    }

    public function test_duplicate_uses_the_rule(): void
    {
        $o = $this->order([$this->line($this->g18, 1), $this->line($this->g5, 1), $this->line($this->g0, 1)], ['discount_type' => 'percent', 'discount_value' => 10]);
        $before = (int) Order::max('id');
        $this->post($this->s() . "/orders/{$o->id}/duplicate")->assertRedirect();
        $copy = Order::where('id', '>', $before)->sole();
        // the copy keeps the 170 discount amount: GST 184.50, total 1,714.50 - the same as the original
        $this->assertSame(['1700.00', '170.00', '184.50', '0.00', '1714.50'], $this->totals($copy));
        $this->assertSame(['162.00', '22.50', '0.00'], $this->lineGst($copy));
    }

    public function test_the_invoice_shows_the_same_figures(): void
    {
        $o = $this->order([$this->line($this->g18, 1)], ['discount_type' => 'flat', 'discount_value' => 100, 'shipping_cost' => 50]);
        $html = view('invoices.pdf', ['order' => Order::with('customer', 'items.product', 'items.variant')->find($o->id),
            'settings' => collect($this->store->settings)->pluck('value', 'key')])->render();
        foreach (['₹1,000.00', '-₹100.00', '+₹162.00', '+₹50.00', '₹1,112.00'] as $figure) {
            $this->assertStringContainsString($figure, $html, "invoice shows {$figure}");
        }
        $this->assertStringNotContainsString('₹180.00', $html, 'no GST on the undiscounted amount');
    }
}
