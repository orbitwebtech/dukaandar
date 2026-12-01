<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use App\Support\DiscountLimits;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit H1: discounts over their limit are refused, on create and on edit.
 *  - A line discount may not be more than 100 % or more than the line amount (qty x unit price).
 *  - A manual order discount may not be more than 100 % or more than the subtotal after line discounts.
 *  - Money is compared at 2 decimals (3 x 33.30 = 99.89999999999999 still takes 99.90), percentages exactly.
 *  - A refused request writes nothing and starts no transaction: no order, line, stock, coupon, customer or stats change.
 *  - A saved line total, line GST, subtotal or GST total is never negative - not even -0.0 in what PHP sends to the DB.
 *  - With a coupon the manual fields are not used (unchanged): a flat coupon stays capped at the subtotal (N10).
 * tests/fixtures/order_discount_limits.json is SHARED with tests/js/discountLimits.test.mjs (the order form's check).
 */
class OrderDiscountLimitsTest extends TestCase
{
    use StockLedgerFixtures;

    private const BUSINESS_TABLES = ['orders', 'order_items', 'products', 'product_variants', 'stock_movements', 'customers', 'coupons', 'coupon_issuances'];

    private array $cases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->cases = json_decode(file_get_contents(base_path('tests/fixtures/order_discount_limits.json')), true)['cases'];
    }

    // ------------------------------------------------------------------------------------------------ helpers

    /** Each fixture row as its own product (the row's GST rate and price, plenty of stock); the order lines to post. */
    private function itemsFor(array $case, string $tag): array
    {
        $items = [];
        foreach ($case['rows'] as $r => $row) {
            $product = $this->product(['name' => "{$tag} row {$r}", 'sku' => "{$tag}-R{$r}", 'tax_rate' => $row['tax_rate'],
                'selling_price' => $row['unit_price'], 'stock_qty' => 1000]);
            $items[] = ['product_id' => $product->id, 'variant_id' => null, 'qty' => $row['qty'], 'unit_price' => $row['unit_price'],
                'line_discount_type' => $row['line_discount_type'], 'line_discount_value' => $row['line_discount_value']];
        }
        return $items;
    }

    private function caseFields(array $case, array $over = []): array
    {
        return $over + ['status' => 'confirmed', 'discount_type' => $case['discount_type'], 'discount_value' => $case['discount_value'],
            'shipping_cost' => $case['shipping_cost']];
    }

    private function useTaxMode(bool $pricesIncludeTax): void
    {
        $this->store->setSetting('prices_include_tax', $pricesIncludeTax ? '1' : '0');
    }

    /** Every business table, row for row. */
    private function snapshot(): array
    {
        return collect(self::BUSINESS_TABLES)
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
    }

    /**
     * Runs $send and returns [its response, every write statement it ran, the values it wrote to orders / order_items, the
     * transactions it started]. (Stock history legitimately stores negative quantity changes, so only the order tables'
     * values are collected.) The listeners stay registered for the rest of the test, so they only record while $send runs.
     */
    private function record(callable $send): array
    {
        $recording = true;
        $writes = [];
        $bindings = [];
        $transactions = 0;
        DB::listen(function ($query) use (&$recording, &$writes, &$bindings) {
            if (!$recording || !preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                return;
            }
            $writes[] = $query->sql;
            if (preg_match('/^\s*(?:insert\s+into|update)\s+[`"]?(?:orders|order_items)[`"]?\s/i', $query->sql)) {
                array_push($bindings, ...$query->bindings);
            }
        });
        Event::listen(TransactionBeginning::class, function () use (&$recording, &$transactions) {
            if ($recording) {
                $transactions++;
            }
        });
        $response = $send();
        $recording = false;

        return [$response, $writes, $bindings, $transactions];
    }

    /** field => message of the last response (one message per field). The session may hold the error bag serialized. */
    private function fieldErrors(): array
    {
        $bag = session('errors');
        $all = is_object($bag) ? $bag->getBag('default')->toArray() : (is_array($bag) ? ($bag['default']['messages'] ?? []) : []);
        ksort($all);
        return array_map(fn ($messages) => implode(' | ', $messages), $all);
    }

    /** A refused request: exactly these field errors, no write, no transaction, every business table unchanged. */
    private function assertRefused(callable $send, array $expectedErrors, string $label): void
    {
        $before = $this->snapshot();
        [$response, $writes, , $transactions] = $this->record($send);
        $response->assertRedirect();
        ksort($expectedErrors);
        $this->assertSame($expectedErrors, $this->fieldErrors(), "{$label}: exactly these field errors");
        $this->assertSame([], $writes, "{$label}: no write statement");
        $this->assertSame(0, $transactions, "{$label}: no transaction started (refused before the order's locks)");
        $this->assertSame($before, $this->snapshot(), "{$label}: every business table unchanged");
    }

    /** An accepted request: no errors, and no negative number - not even -0.0 - in any value it sent with a write. */
    private function assertAccepted(callable $send, string $label): void
    {
        [$response, , $bindings] = $this->record($send);
        $response->assertSessionHasNoErrors()->assertRedirect();
        $negative = array_values(array_filter($bindings, fn ($b) => is_numeric($b) && str_starts_with((string) $b, '-')));
        $this->assertSame([], $negative, "{$label}: no negative value and no -0.0 sent to the database");
    }

    private function floats(array $values): array
    {
        return array_map(fn ($v) => is_array($v) ? $this->floats($v) : (float) $v, $values);
    }

    private function assertTotals(Order $order, array $expected, string $label): void
    {
        $order->refresh();
        $lines = $order->items()->orderBy('id')->get();
        $saved = [
            'subtotal' => (float) $order->subtotal, 'discount' => (float) $order->discount_amount, 'tax' => (float) $order->tax_total,
            'shipping' => (float) $order->shipping_cost, 'total' => (float) $order->total,
            'line_totals' => $lines->map(fn ($l) => (float) $l->line_total)->all(), 'line_gst' => $lines->map(fn ($l) => (float) $l->tax_amount)->all(),
        ];
        $this->assertSame($this->floats($expected), $saved, "{$label}: the saved totals (= the form preview)");
        $this->assertNothingNegative($order, $label);
    }

    /** As stored: no negative amount, and the order discount never above the subtotal. */
    private function assertNothingNegative(Order $order, string $label): void
    {
        $row = DB::table('orders')->where('id', $order->id)->first();
        foreach (['subtotal', 'discount_amount', 'tax_total', 'shipping_cost', 'total'] as $column) {
            $this->assertFalse(str_starts_with((string) $row->$column, '-'), "{$label}: orders.{$column} = {$row->$column}");
        }
        foreach (DB::table('order_items')->where('order_id', $order->id)->get() as $line) {
            foreach (['line_discount_amount', 'line_total', 'tax_amount'] as $column) {
                $this->assertFalse(str_starts_with((string) $line->$column, '-'), "{$label}: order_items.{$column} = {$line->$column}");
            }
        }
        $this->assertLessThanOrEqual(DiscountLimits::paise((float) $row->subtotal), DiscountLimits::paise((float) $row->discount_amount),
            "{$label}: the discount is never above the subtotal");
    }

    private function postOrder(array $items, array $fields)
    {
        return $this->post($this->s() . '/orders', $this->orderPayload($items, $fields));
    }

    private function putOrder(Order $order, array $items, array $fields)
    {
        return $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($items, $fields));
    }

    /** A valid order of the same products (no discounts), to edit into the case. */
    private function baseOrderFor(array $items, string $status = 'confirmed'): Order
    {
        $plain = array_map(fn ($i) => array_merge($i, ['line_discount_type' => null, 'line_discount_value' => 0]), $items);
        return $this->createOrder($plain, ['status' => $status]);
    }

    private function coupon(string $code, string $type, float $value): Coupon
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $type,
            'discount_value' => $value, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        return $coupon;
    }

    // ------------------------------------------------------------------------------------------------ the shared fixture

    public function test_every_fixture_case_on_create(): void
    {
        foreach ($this->cases as $n => $case) {
            $this->useTaxMode($case['prices_include_tax']);
            $items = $this->itemsFor($case, "C{$n}");
            $label = "create: {$case['name']}";
            if ($case['expected']['accepted']) {
                $before = (int) Order::max('id');
                $this->assertAccepted(fn () => $this->postOrder($items, $this->caseFields($case)), $label);
                $this->assertTotals(Order::where('id', '>', $before)->sole(), $case['expected']['totals'], $label);
            } else {
                $this->assertRefused(fn () => $this->postOrder($items, $this->caseFields($case)), $case['expected']['errors'], $label);
            }
        }
    }

    public function test_every_fixture_case_on_edit(): void
    {
        foreach ($this->cases as $n => $case) {
            $this->useTaxMode($case['prices_include_tax']); // the order is saved in this mode, and an edit keeps it (M2)
            $items = $this->itemsFor($case, "E{$n}");
            $order = $this->baseOrderFor($items);
            $label = "edit: {$case['name']}";
            if ($case['expected']['accepted']) {
                $this->assertAccepted(fn () => $this->putOrder($order, $items, $this->caseFields($case)), $label);
                $this->assertTotals($order, $case['expected']['totals'], $label);
            } else {
                $this->assertRefused(fn () => $this->putOrder($order, $items, $this->caseFields($case)), $case['expected']['errors'], $label);
            }
        }
    }

    public function test_the_float_boundary_never_sends_a_negative_zero_to_the_database(): void
    {
        // 3 x 33.30 = 99.89999999999999: less 99.90 leaves -0.00000000000001, which PHP rounds to -0.0
        $this->assertSame(99.89999999999999, 3 * 33.30);
        $this->assertSame('-0', (string) round(3 * 33.30 - 99.90, 2), 'the float noise H1 must not save');
        $this->assertSame('0', (string) DiscountLimits::money(3 * 33.30 - 99.90));
        $this->assertSame(DiscountLimits::paise(99.90), DiscountLimits::paise(3 * 33.30), 'compared in paise: equal');

        $line = $this->product(['name' => 'Kurta', 'sku' => 'NZ-1', 'tax_rate' => 18, 'selling_price' => 33.30, 'stock_qty' => 100]);
        $items = [['product_id' => $line->id, 'variant_id' => null, 'qty' => 3, 'unit_price' => 33.30, 'line_discount_type' => 'flat', 'line_discount_value' => 99.90]];
        foreach ([false, true] as $inclusive) {
            $this->useTaxMode($inclusive);
            $before = (int) Order::max('id');
            $this->assertAccepted(fn () => $this->postOrder($items, ['status' => 'confirmed', 'discount_type' => 'percent', 'discount_value' => 10]), 'create');
            $order = Order::where('id', '>', $before)->sole();
            $this->assertNothingNegative($order, 'create');
            $this->assertAccepted(fn () => $this->putOrder($order, $items, ['status' => 'delivered', 'notes' => 'edited']), 'edit');
            $this->assertNothingNegative($order, 'edit');
            $this->assertSame([0.0, 0.0, 0.0, 0.0], [(float) $order->fresh()->subtotal, (float) $order->fresh()->tax_total,
                (float) $order->items()->value('line_total'), (float) $order->items()->value('tax_amount')]);
        }
    }

    // ------------------------------------------------------------------------------------------------ statuses

    public function test_draft_and_cancelled_orders_follow_the_same_limits(): void
    {
        $over = ['discount_type' => 'percent', 'discount_value' => 150];
        foreach (['draft', 'cancelled', 'delivered'] as $status) {
            $this->assertRefused(fn () => $this->postOrder([$this->line($this->shirt, 1)], ['status' => $status] + $over),
                ['discount_value' => DiscountLimits::ORDER_PERCENT], "create {$status}");
            $this->assertAccepted(fn () => $this->postOrder([$this->line($this->shirt, 1)], ['status' => $status, 'discount_type' => 'percent', 'discount_value' => 100]),
                "create {$status} at 100%");
        }
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed']);
        $this->assertRefused(fn () => $this->putOrder($order, [$this->line($this->shirt, 2)], ['status' => 'cancelled', 'discount_type' => 'flat', 'discount_value' => 199.01]),
            ['discount_value' => DiscountLimits::subtotalExceeded(199)], 'edit to cancelled');
        $this->assertAccepted(fn () => $this->putOrder($order, [$this->line($this->shirt, 2)], ['status' => 'cancelled', 'discount_type' => 'flat', 'discount_value' => 199]),
            'edit to cancelled at the subtotal');
        $this->assertSame(['cancelled', 199.0, 0.0], [$order->fresh()->status, (float) $order->fresh()->discount_amount, (float) $order->fresh()->total]);
    }

    // ------------------------------------------------------------------------------------------------ no side effects

    public function test_a_refused_edit_of_a_delivered_order_changes_nothing(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)], ['status' => 'delivered']);
        $this->assertSame(48, $this->shirt->fresh()->stock_qty, 'stock taken by the delivered order');
        $this->assertRefused(fn () => $this->putOrder($order, [$this->line($this->shirt, 5), $this->line($this->saree, 1, $this->red)],
            ['status' => 'delivered', 'discount_type' => 'flat', 'discount_value' => 9999]), ['discount_value' => DiscountLimits::subtotalExceeded(5 * 99.5 + 300.5)], 'edit');
        $line = $this->line($this->shirt, 2) + ['line_discount_type' => 'flat', 'line_discount_value' => 199.01];
        $this->assertRefused(fn () => $this->putOrder($order, [$line], ['status' => 'cancelled']),
            ['items.0.line_discount_value' => DiscountLimits::lineAmountExceeded(199)], 'edit to cancelled with a line over its amount');
        $this->assertSame(48, $this->shirt->fresh()->stock_qty);
    }

    public function test_a_refused_order_redeems_no_coupon_and_creates_no_quick_add_customer(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10);
        $over = $this->line($this->shirt, 1) + ['line_discount_type' => 'percent', 'line_discount_value' => 101];
        $this->assertRefused(fn () => $this->postOrder([$over], ['status' => 'delivered', 'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10]),
            ['items.0.line_discount_value' => DiscountLimits::LINE_PERCENT], 'with a coupon');
        $this->assertSame([0, null], [(int) $coupon->fresh()->times_redeemed, CouponIssuance::where('coupon_id', $coupon->id)->value('used_at')]);

        $quickAdd = ['customer_id' => null, 'new_customer' => ['name' => 'Walk-in Meera', 'whatsapp' => '+919812345678']];
        $this->assertRefused(fn () => $this->post($this->s() . '/orders', array_merge($this->orderPayload([$this->line($this->shirt, 1)],
            ['status' => 'delivered', 'discount_type' => 'flat', 'discount_value' => 100]), $quickAdd)),
            ['discount_value' => DiscountLimits::subtotalExceeded(99.5)], 'with a quick-add customer');
        $this->assertSame(0, \App\Models\Customer::where('name', 'Walk-in Meera')->count());
    }

    // ------------------------------------------------------------------------------------------------ coupons (unchanged)

    public function test_with_a_coupon_the_manual_fields_are_not_checked_and_a_flat_coupon_stays_capped(): void
    {
        $this->useTaxMode(false);
        $gst = $this->product(['name' => 'GST Kurta', 'sku' => 'CPN-1', 'tax_rate' => 18, 'selling_price' => 100, 'stock_qty' => 100]);
        $this->coupon('FLAT300', 'flat', 300);
        $line = fn (int $qty) => ['product_id' => $gst->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => 100];
        // the form posts an applied coupon's terms in the discount fields (N2): 300 flat on a 200 order is the coupon, not a manual entry
        $before = (int) Order::max('id');
        $this->assertAccepted(fn () => $this->postOrder([$line(2)], ['status' => 'confirmed', 'coupon_code' => 'FLAT300', 'discount_type' => 'flat', 'discount_value' => 300]), 'create');
        $order = Order::where('id', '>', $before)->sole();
        // H2: GST is charged on the amount after the discount - capped at the whole subtotal, nothing is left (was 36)
        $this->assertSame(['FLAT300', 200.0, 0.0], [$order->coupon_code, (float) $order->discount_amount, (float) $order->total], 'capped at the subtotal, as before');
        // N10: kept on its saved terms through an edit that lowers the subtotal - capped again, never negative
        $this->assertAccepted(fn () => $this->putOrder($order, [$line(1)], ['status' => 'confirmed', 'coupon_code' => 'FLAT300', 'discount_type' => 'flat', 'discount_value' => 300]), 'edit');
        $this->assertSame([100.0, 0.0], [(float) $order->fresh()->discount_amount, (float) $order->fresh()->total], 'H2: no GST left on a fully discounted order (was 18)');
        $this->assertNothingNegative($order, 'kept coupon');
    }

    public function test_a_kept_coupon_never_gives_a_negative_discount(): void
    {
        $this->coupon('FLAT50', 'flat', 50);
        $this->coupon('PCT10', 'percent', 10);
        foreach (['FLAT50' => ['flat', 50], 'PCT10' => ['percent', 10]] as $code => [$type, $value]) {
            $terms = ['status' => 'confirmed', 'coupon_code' => $code, 'discount_type' => $type, 'discount_value' => $value, 'shipping_cost' => 15];
            $order = $this->createOrder([$this->line($this->shirt, 2)], $terms);
            // a line over its amount would have made the subtotal negative (and the kept coupon's discount with it): refused
            $over = $this->line($this->shirt, 2) + ['line_discount_type' => 'flat', 'line_discount_value' => 500];
            $this->assertRefused(fn () => $this->putOrder($order, [$over], $terms), ['items.0.line_discount_value' => DiscountLimits::lineAmountExceeded(199)], "{$code}: over the line");
            // the whole line free: subtotal 0, the kept coupon takes 0 (not negative), shipping is still charged
            $free = $this->line($this->shirt, 2) + ['line_discount_type' => 'percent', 'line_discount_value' => 100];
            $this->assertAccepted(fn () => $this->putOrder($order, [$free], $terms), "{$code}: free line");
            $this->assertSame([0.0, 0.0, 15.0, $code], [(float) $order->fresh()->subtotal, (float) $order->fresh()->discount_amount, (float) $order->fresh()->total, $order->fresh()->coupon_code]);
            $this->assertNothingNegative($order, $code);
        }
    }

    // ------------------------------------------------------------------------------------------------ crafted huge values

    public function test_crafted_huge_flat_discounts_are_refused_and_no_negative_line_is_saved(): void
    {
        // a crafted flat discount of 10^17 (as a number and as a string) and 9.3 x 10^16: in paise these do not fit a PHP
        // integer, and an int comparison wrapped around and let them through - line and manual order discount, create and edit
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        foreach ([1e17, '100000000000000000', 9.3e16] as $huge) {
            $line = $this->line($this->shirt, 1) + ['line_discount_type' => 'flat', 'line_discount_value' => $huge];
            $this->assertRefused(fn () => $this->postOrder([$line], ['status' => 'confirmed']),
                ['items.0.line_discount_value' => DiscountLimits::lineAmountExceeded(99.5)], "create: line flat {$huge}");
            $this->assertRefused(fn () => $this->putOrder($order, [$line], ['status' => 'confirmed']),
                ['items.0.line_discount_value' => DiscountLimits::lineAmountExceeded(99.5)], "edit: line flat {$huge}");
            $fields = ['status' => 'confirmed', 'discount_type' => 'flat', 'discount_value' => $huge];
            $this->assertRefused(fn () => $this->postOrder([$this->line($this->shirt, 1)], $fields),
                ['discount_value' => DiscountLimits::subtotalExceeded(99.5)], "create: order flat {$huge}");
            $this->assertRefused(fn () => $this->putOrder($order, [$this->line($this->shirt, 1)], $fields),
                ['discount_value' => DiscountLimits::subtotalExceeded(99.5)], "edit: order flat {$huge}");
        }
        $this->assertSame(0, DB::table('order_items')->where('line_total', '<', 0)->count(), 'no negative line total saved');
        $this->assertSame(0, DB::table('orders')->where('subtotal', '<', 0)->count(), 'no negative subtotal saved');
        $this->assertSame(1, Order::count(), 'only the base order exists');

        // the comparison keeps its order for huge amounts, and the 2-decimal boundary is unchanged
        $this->assertGreaterThan(DiscountLimits::paise(100), DiscountLimits::paise(1e17));
        $this->assertGreaterThan(DiscountLimits::paise(100), DiscountLimits::paise(9.3e16));
        $this->assertGreaterThan(DiscountLimits::paise(1e17), DiscountLimits::paise(1e18));
        $this->assertSame(DiscountLimits::paise(99.90), DiscountLimits::paise(3 * 33.30), '3 x 33.30 still takes 99.90');
        $this->assertSame(DiscountLimits::paise(99.99), DiscountLimits::paise(3 * 33.33));
        $this->assertGreaterThan(DiscountLimits::paise(100), DiscountLimits::paise(100.01));
    }

    // ------------------------------------------------------------------------------------------------ older orders

    public function test_an_order_saved_over_the_limit_before_h1_is_refused_on_edit_but_its_status_can_still_change(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed']);
        // as a pre-H1 save would have stored it: a 150 % line discount, a negative line and subtotal
        DB::table('order_items')->where('order_id', $order->id)->update(['line_discount_type' => 'percent', 'line_discount_value' => 150,
            'line_discount_amount' => 149.25, 'line_total' => -49.75]);
        DB::table('orders')->where('id', $order->id)->update(['subtotal' => -49.75, 'total' => 0]);
        $resubmitted = $this->line($this->shirt, 1) + ['line_discount_type' => 'percent', 'line_discount_value' => 150];
        $this->assertRefused(fn () => $this->putOrder($order, [$resubmitted], ['status' => 'confirmed']),
            ['items.0.line_discount_value' => DiscountLimits::LINE_PERCENT], 'edit as saved');
        $this->patch("{$this->s()}/orders/{$order->id}/quick", ['status' => 'cancelled', 'payment_status' => 'pending', 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status, 'the order page status change does not re-check discounts');
    }
}
