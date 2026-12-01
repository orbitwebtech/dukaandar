<?php

namespace Tests\Feature;

use App\Models\Order;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit M2: editing an order keeps its historical GST. A line already on the order keeps the GST rate it was
 * saved with (D-M2-1) - its tax amount is recomputed from that rate when its quantity, price or discount changes; a line
 * added during the edit, or a line whose product or variant was replaced, takes the product's current rate (D-M2-2,
 * D-M2-4); and the order keeps the "prices include tax" mode it was saved with (D-M2-3). Creating an order is unchanged
 * (current rate, current store setting).
 */
class OrderHistoricalTaxTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->shirt->update(['tax_rate' => 5]);
        $this->cap->update(['tax_rate' => 12]);
        $this->saree->update(['tax_rate' => 5]);
    }

    private function edit(Order $order, array $lines, array $over = [])
    {
        return $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($lines, $over + ['status' => $order->fresh()->status]));
    }

    private function lines(Order $order): array
    {
        return $order->fresh()->items()->orderBy('id')->get()
            ->map(fn ($i) => [(int) $i->product_id, $i->variant_id ? (int) $i->variant_id : null, (int) $i->qty, (float) $i->tax_rate, (float) $i->tax_amount])->all();
    }

    private function money(Order $order): array
    {
        $o = $order->fresh();
        return [(float) $o->subtotal, (float) $o->tax_total, (float) $o->total, (bool) $o->prices_include_tax];
    }

    public function test_a_note_only_edit_keeps_the_saved_rate_and_totals_after_the_product_rate_changes(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $before = [$this->lines($order), $this->money($order)];
        $this->assertSame([[$this->shirt->id, null, 1, 5.0, 4.98]], $before[0]);

        $this->shirt->update(['tax_rate' => 18]);
        $this->edit($order, [$this->line($this->shirt, 1)], ['notes' => 'fixed a typo'])->assertSessionHasNoErrors();

        $this->assertSame($before, [$this->lines($order), $this->money($order)], 'rate, tax and total unchanged');
        $this->assertSame('fixed a typo', $order->fresh()->notes);
    }

    public function test_an_edit_keeps_the_orders_saved_prices_include_tax_mode(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed']); // saved exclusive (setting unset)
        $before = $this->money($order);
        $this->assertSame([199.0, 9.95, 208.95, false], $before);

        $this->store->setSetting('prices_include_tax', '1');
        $this->edit($order, [$this->line($this->shirt, 2)], ['notes' => 'n'])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->money($order), 'still exclusive, same totals');

        // and an order saved inclusive stays inclusive after the setting is switched back off
        $incl = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']);
        $this->assertTrue($this->money($incl)[3]);
        $inclBefore = $this->money($incl);
        $this->store->setSetting('prices_include_tax', '0');
        $this->edit($incl, [$this->line($this->cap, 1)], ['notes' => 'n'])->assertSessionHasNoErrors();
        $this->assertSame($inclBefore, $this->money($incl));
    }

    public function test_changing_the_quantity_or_price_of_an_existing_line_keeps_its_saved_rate(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->shirt->update(['tax_rate' => 18]);

        $this->edit($order, [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 3, 'unit_price' => 100]])->assertSessionHasNoErrors();
        // 3 x 100 = 300 at the SAVED 5% = 15.00 (not 18% = 54.00)
        $this->assertSame([[$this->shirt->id, null, 3, 5.0, 15.0]], $this->lines($order));
        $this->assertSame([300.0, 15.0, 315.0, false], $this->money($order));
    }

    public function test_a_line_added_during_an_edit_takes_the_current_rate(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->shirt->update(['tax_rate' => 18]);
        $this->cap->update(['tax_rate' => 28]);

        $this->edit($order, [$this->line($this->shirt, 1), $this->line($this->cap, 1)])->assertSessionHasNoErrors();
        $this->assertSame([
            [$this->shirt->id, null, 1, 5.0, 4.98],   // existing line: saved 5%
            [$this->cap->id, null, 1, 28.0, 27.86],    // new line: current 28%
        ], $this->lines($order));
        $this->assertSame([199.0, 32.84, 231.84, false], $this->money($order));
    }

    public function test_replacing_a_lines_product_treats_it_as_a_new_line(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->shirt->update(['tax_rate' => 18]);
        $this->cap->update(['tax_rate' => 28]);

        $this->edit($order, [$this->line($this->cap, 1)])->assertSessionHasNoErrors();
        $this->assertSame([[$this->cap->id, null, 1, 28.0, 27.86]], $this->lines($order), 'the cap takes its current rate');

        // putting the shirt back now is a new line too: the shirt's current 18%
        $this->edit($order, [$this->line($this->shirt, 1)])->assertSessionHasNoErrors();
        $this->assertSame([[$this->shirt->id, null, 1, 18.0, 17.91]], $this->lines($order));
    }

    public function test_replacing_a_variant_treats_it_as_a_new_line_while_the_untouched_variant_keeps_its_rate(): void
    {
        $order = $this->createOrder([$this->line($this->saree, 1, $this->red), $this->line($this->saree, 1, $this->blue)], ['status' => 'confirmed']);
        $this->saree->update(['tax_rate' => 12]);

        // red stays, blue is replaced by green
        $this->edit($order, [$this->line($this->saree, 1, $this->red), $this->line($this->saree, 1, $this->green)])->assertSessionHasNoErrors();
        $this->assertSame([
            [$this->saree->id, $this->red->id, 1, 5.0, 15.03],     // 300.50 at the saved 5%
            [$this->saree->id, $this->green->id, 1, 12.0, 36.06],  // 300.50 at the current 12%
        ], $this->lines($order));
    }

    public function test_repeated_lines_of_the_same_item_each_keep_their_own_saved_rate(): void
    {
        // the first shirt line saved at 5%; an edit after a rate change adds a second shirt line (new: 18%)
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->shirt->update(['tax_rate' => 18]);
        $this->edit($order, [$this->line($this->shirt, 1), $this->line($this->shirt, 2)])->assertSessionHasNoErrors();
        $this->assertSame([[$this->shirt->id, null, 1, 5.0, 4.98], [$this->shirt->id, null, 2, 18.0, 35.82]], $this->lines($order));

        // a later note-only edit keeps both rates, line by line
        $this->shirt->update(['tax_rate' => 28]);
        $this->edit($order, [$this->line($this->shirt, 1), $this->line($this->shirt, 2)], ['notes' => 'n'])->assertSessionHasNoErrors();
        $this->assertSame([[$this->shirt->id, null, 1, 5.0, 4.98], [$this->shirt->id, null, 2, 18.0, 35.82]], $this->lines($order));

        // the same unchanged lines sent in the other order: each keeps ITS rate (matched as identical lines first)
        $this->edit($order, [$this->line($this->shirt, 2), $this->line($this->shirt, 1)], ['notes' => 'reordered'])->assertSessionHasNoErrors();
        $this->assertSame([[$this->shirt->id, null, 2, 18.0, 35.82], [$this->shirt->id, null, 1, 5.0, 4.98]], $this->lines($order));
    }

    public function test_a_line_of_an_archived_product_keeps_its_saved_rate(): void
    {
        $order = $this->createOrder([$this->line($this->cap, 1), $this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->cap->update(['tax_rate' => 28]);
        $this->delete("{$this->s()}/products/{$this->cap->id}")->assertRedirect(); // archive; the order keeps its line
        $this->assertSoftDeleted('products', ['id' => $this->cap->id]);

        $this->edit($order, [$this->line($this->cap, 1), $this->line($this->shirt, 1)], ['notes' => 'n'])->assertSessionHasNoErrors();
        $this->assertSame(12.0, $this->lines($order)[0][3], 'archived cap line: saved 12%');
    }

    public function test_a_delivered_order_edit_and_a_status_change_keep_the_saved_rates(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'delivered']);
        $before = $this->money($order);
        $this->shirt->update(['tax_rate' => 18]);
        $this->edit($order, [$this->line($this->shirt, 2)], ['status' => 'delivered', 'notes' => 'n'])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->money($order));
        $this->edit($order, [$this->line($this->shirt, 2)], ['status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->money($order));
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty, 'stock moved back as before (no longer delivered)');
    }

    public function test_the_invoice_prints_the_preserved_values(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed']);
        $this->shirt->update(['tax_rate' => 18]);
        $this->edit($order, [$this->line($this->shirt, 2)], ['notes' => 'n'])->assertSessionHasNoErrors();

        $o = $order->fresh()->load('customer', 'items.product', 'items.variant');
        $html = view('invoices.pdf', ['order' => $o, 'settings' => collect($this->store->settings)->pluck('value', 'key')])->render();
        $this->assertStringContainsString('9.95', $html, 'GST at the saved 5%');
        $this->assertStringContainsString('208.95', $html, 'the saved total');
        $this->assertStringNotContainsString('234.82', $html, 'not re-priced at 18%');
        $this->get("{$this->s()}/orders/{$order->id}/invoice-pdf")->assertOk();
    }

    public function test_creating_an_order_still_uses_the_current_rate_and_setting(): void
    {
        $this->shirt->update(['tax_rate' => 18]);
        $this->store->setSetting('prices_include_tax', '1');
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->assertSame([[$this->shirt->id, null, 1, 18.0, 15.18]], $this->lines($order));
        $this->assertTrue($this->money($order)[3]);
    }

    // ---------------------------------------------------------------- duplicating: a NEW draft order, today's GST

    private function duplicate(Order $order): Order
    {
        $before = (int) Order::max('id');
        $this->post("{$this->s()}/orders/{$order->id}/duplicate")->assertRedirect();

        return Order::where('id', '>', $before)->sole();
    }

    public function test_a_duplicate_uses_the_current_rate_and_the_current_prices_include_tax_setting(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed']); // 5%, exclusive
        $original = [$this->lines($order), $this->money($order)];
        $this->shirt->update(['tax_rate' => 18]);
        $this->store->setSetting('prices_include_tax', '1');

        $copy = $this->duplicate($order);
        // inclusive now: 199 incl. 18% GST -> tax 199 x 18 / 118 = 30.36, total 199
        $this->assertSame([[$this->shirt->id, null, 2, 18.0, 30.36]], $this->lines($copy));
        $this->assertSame([199.0, 30.36, 199.0, true], $this->money($copy));
        $this->assertSame('draft', $copy->status);

        $this->assertSame($original, [$this->lines($order), $this->money($order)], 'the original keeps its historical GST');
    }

    public function test_a_duplicate_takes_each_products_current_rate_and_recomputes_the_total(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->cap, 1), $this->line($this->saree, 1, $this->red)],
            ['status' => 'delivered', 'discount_type' => 'flat', 'discount_value' => 9, 'shipping_cost' => 50]);
        $original = [$this->lines($order), $this->money($order)];
        $this->shirt->update(['tax_rate' => 18]); // cap stays 12, saree 5 -> 28
        $this->saree->update(['tax_rate' => 28]);

        $copy = $this->duplicate($order);
        // H2: the 9 discount is shared 2.99 / 1.495 / 4.515 by line total (199 / 99.50 / 300.50) before GST:
        // 18 % of 196.01 = 35.28; 12 % of 98.005 = 11.76; 28 % of 295.985 = 82.88 (were 35.82 / 11.94 / 84.14)
        $this->assertSame([
            [$this->shirt->id, null, 2, 18.0, 35.28],
            [$this->cap->id, null, 1, 12.0, 11.76],
            [$this->saree->id, $this->red->id, 1, 28.0, 82.88],
        ], $this->lines($copy));
        // exclusive: subtotal 599 + tax 129.92 - discount 9 + shipping 50 = 769.92 (was tax 131.90, total 771.90)
        $this->assertSame([599.0, 129.92, 769.92, false], $this->money($copy));
        $this->assertSame(['flat', 9.0, 9.0, 50.0], [$copy->discount_type, (float) $copy->discount_value, (float) $copy->discount_amount, (float) $copy->shipping_cost]);
        $this->assertSame($original, [$this->lines($order), $this->money($order)], 'the original keeps its historical GST');
    }

    public function test_editing_a_duplicate_keeps_the_rates_it_was_created_with(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        $this->shirt->update(['tax_rate' => 18]);
        $copy = $this->duplicate($order); // 18% now
        $this->shirt->update(['tax_rate' => 28]);

        $this->edit($copy, [$this->line($this->shirt, 1)], ['status' => 'confirmed', 'notes' => 'confirmed the copy'])->assertSessionHasNoErrors();
        $this->assertSame([[$this->shirt->id, null, 1, 18.0, 17.91]], $this->lines($copy), 'M2: the copy is now an order with its own saved rate');
        $this->assertSame(5.0, $this->lines($order)[0][3], 'the original still 5%');
    }

    public function test_an_order_discount_on_an_inclusive_order_is_still_computed_in_its_saved_mode(): void
    {
        $this->store->setSetting('prices_include_tax', '1');
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed']); // 199 incl. GST
        $this->store->setSetting('prices_include_tax', '0');
        $this->shirt->update(['tax_rate' => 18]);
        $this->edit($order, [$this->line($this->shirt, 2)], ['discount_type' => 'flat', 'discount_value' => 9])->assertSessionHasNoErrors();
        // inclusive: total = subtotal - discount = 190 (an exclusive re-pricing would add the tax on top);
        // H2: the GST inside it is on the 190 paid, at the saved 5 %: 190 x 5 / 105 = 9.05 (was 199 x 5 / 105 = 9.48)
        $this->assertSame([199.0, 9.05, 190.0, true], $this->money($order));
    }
}
