<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Support\DiscountLimits;
use App\Support\OrderAmountLimits as Limits;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit L3: upper limits for an order's amounts.
 *  - Typed values (validation, before anything is read or written; field errors, no banner): unit price up to ₹10,00,000
 *    and shipping up to ₹1,00,000 with at most 2 decimals (exponent forms and infinity refused), quantity up to 10,000 on
 *    every order (cancelled ones too), notes up to 2,000 characters (Hindi included) - also on the order page's status
 *    change, where the notes message is shown in the top banner as well.
 *  - Calculated amounts (inside the order transaction, before the order is written): every amount must fit its MySQL
 *    column; a line's refusal is shown under that line, the order's in the list near Save, and the first one in the top
 *    banner; everything the request wrote is rolled back.
 *  - H1's discount limits answer first, unchanged. SQLite does not enforce column sizes, so every accepted order is also
 *    checked against the MySQL capacities here (the throwaway-MySQL run checks the real thing).
 */
class OrderAmountLimitsTest extends TestCase
{
    use StockLedgerFixtures;

    private const BUSINESS_TABLES = ['orders', 'order_items', 'products', 'product_variants', 'stock_movements', 'customers', 'coupons', 'coupon_issuances'];
    private const CAPACITY = [
        'orders' => ['subtotal' => Limits::DECIMAL_12_2_MAX, 'discount_value' => Limits::DECIMAL_10_2_MAX, 'discount_amount' => Limits::DECIMAL_12_2_MAX,
            'tax_total' => Limits::DECIMAL_12_2_MAX, 'shipping_cost' => Limits::DECIMAL_12_2_MAX, 'total' => Limits::DECIMAL_12_2_MAX],
        'order_items' => ['qty' => Limits::INT_MAX, 'unit_price' => Limits::DECIMAL_10_2_MAX, 'line_discount_value' => Limits::DECIMAL_10_2_MAX,
            'line_discount_amount' => Limits::DECIMAL_10_2_MAX, 'line_total' => Limits::DECIMAL_12_2_MAX, 'tax_amount' => Limits::DECIMAL_10_2_MAX],
    ];

    private Product $p0;    // ₹10,00,000, no GST
    private Product $p18;   // ₹10,00,000, 18 % GST
    private Product $small; // ₹100, no GST

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->p0 = $this->product(['name' => 'Gold Zari Saree', 'sku' => 'L3-P0', 'tax_rate' => 0, 'selling_price' => 1000000, 'stock_qty' => 1000000]);
        $this->p18 = $this->product(['name' => 'Bridal Lehenga', 'sku' => 'L3-P18', 'tax_rate' => 18, 'selling_price' => 1000000, 'stock_qty' => 1000000]);
        $this->small = $this->product(['name' => 'Cotton Kurta', 'sku' => 'L3-S', 'tax_rate' => 0, 'selling_price' => 100, 'stock_qty' => 1000000]);
    }

    // ------------------------------------------------------------------------------------------------ helpers

    private function row(Product $p, $qty, $price, ?string $type = null, $value = 0): array
    {
        return ['product_id' => $p->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => $price, 'line_discount_type' => $type, 'line_discount_value' => $value];
    }

    private function postOrder(array $items, array $fields = [])
    {
        return $this->post($this->s() . '/orders', $this->orderPayload($items, $fields + ['status' => 'confirmed']));
    }

    private function putOrder(Order $order, array $items, array $fields = [])
    {
        return $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($items, $fields + ['status' => 'confirmed']));
    }

    private function baseOrder(string $status = 'confirmed'): Order
    {
        return $this->createOrder([$this->row($this->small, 1, 100)], ['status' => $status]);
    }

    private function snapshot(): array
    {
        return collect(self::BUSINESS_TABLES)
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
    }

    /** Runs $send: [its response, the write statements it ran, the transactions it started] (listeners record only meanwhile). */
    private function record(callable $send): array
    {
        $recording = true;
        $writes = [];
        $transactions = 0;
        DB::listen(function ($q) use (&$recording, &$writes) {
            if ($recording && preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql)) $writes[] = $q->sql;
        });
        Event::listen(TransactionBeginning::class, function () use (&$recording, &$transactions) { if ($recording) $transactions++; });
        $response = $send();
        $recording = false;
        return [$response, $writes, $transactions];
    }

    /** field => message of the last response (the session may hold the error bag serialized). */
    private function fieldErrors(): array
    {
        $bag = session('errors');
        $all = is_object($bag) ? $bag->getBag('default')->toArray() : (is_array($bag) ? ($bag['default']['messages'] ?? []) : []);
        ksort($all);
        return array_map(fn ($messages) => implode(' | ', (array) $messages), $all);
    }

    /** A typed value over its limit: exactly these field errors, no banner, no transaction, no write, nothing changed. */
    private function assertFieldRefused(callable $send, array $expected, string $label): void
    {
        $before = $this->snapshot();
        [$response, $writes, $transactions] = $this->record($send);
        $response->assertRedirect();
        ksort($expected);
        $this->assertSame($expected, $this->fieldErrors(), "{$label}: exactly these field errors");
        $this->assertNull(session('error'), "{$label}: a field error has no top banner");
        $this->assertSame([], $writes, "{$label}: no write");
        $this->assertSame(0, $transactions, "{$label}: refused before the order transaction");
        $this->assertSame($before, $this->snapshot(), "{$label}: nothing changed");
    }

    /** A calculated amount over its column: exactly these errors, this banner, and everything rolled back. */
    private function assertCapacityRefused(callable $send, array $expected, string $banner, string $label): void
    {
        $before = $this->snapshot();
        $response = $send();
        $response->assertRedirect();
        ksort($expected);
        $this->assertSame($expected, $this->fieldErrors(), "{$label}: exactly these errors (under the line / in the list near Save)");
        $this->assertSame($banner, session('error'), "{$label}: the top banner");
        $this->assertSame($before, $this->snapshot(), "{$label}: everything the request wrote was rolled back");
    }

    /** Accepted, and every saved amount fits its MySQL column (2 decimals at most), notes within 2,000 characters. */
    private function assertAcceptedAndFits($response, Order $order, string $label): void
    {
        $response->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull(session('error'), "{$label}: no banner");
        $rows = ['orders' => [DB::table('orders')->where('id', $order->id)->first()], 'order_items' => DB::table('order_items')->where('order_id', $order->id)->get()->all()];
        foreach ($rows as $table => $list) {
            foreach ($list as $row) {
                foreach (self::CAPACITY[$table] as $column => $max) {
                    $value = (float) $row->$column;
                    $this->assertTrue(is_finite($value) && abs($value) <= $max, "{$label}: {$table}.{$column} = {$row->$column} fits its column");
                    if ($column !== 'qty') $this->assertSame(round($value, 2), $value, "{$label}: {$table}.{$column} has at most 2 decimals");
                }
            }
        }
        $this->assertLessThanOrEqual(Limits::NOTES_MAX, mb_strlen((string) $rows['orders'][0]->notes), "{$label}: notes");
    }

    private function newestOrder(int $after): Order
    {
        return Order::where('id', '>', $after)->sole();
    }

    private function coupon(string $code, ?Customer $customer = null): Coupon
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => 'percent', 'discount_value' => 10,
            'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => ($customer ?? $this->customer)->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        return $coupon;
    }

    // ------------------------------------------------------------------------------------------------ typed values

    /** [label, items, fields, expected field errors or null when accepted] */
    private function fieldCases(): array
    {
        $s = $this->small;
        $p0 = $this->p0;
        $kurta = fn (array $f) => [[$this->row($s, 1, 100)], $f];
        return [
            ['quantity 10,000', [$this->row($s, 10000, 1)], [], null],
            ['quantity 10,001', [$this->row($s, 10001, 1)], [], ['items.0.qty' => Limits::QTY_TOO_LARGE]],
            ['unit price ₹9,99,999.99', [$this->row($p0, 1, 999999.99)], [], null],
            ['unit price ₹10,00,000', [$this->row($p0, 1, 1000000)], [], null],
            ['unit price ₹10,00,000.01', [$this->row($p0, 1, 1000000.01)], [], ['items.0.unit_price' => Limits::UNIT_PRICE_TOO_LARGE]],
            ['unit price ₹1,00,00,000 (one extra zero)', [$this->row($p0, 1, 10000000)], [], ['items.0.unit_price' => Limits::UNIT_PRICE_TOO_LARGE]],
            ['unit price: a 13-digit barcode', [$this->row($p0, 1, 8901234567890)], [], ['items.0.unit_price' => Limits::UNIT_PRICE_TOO_LARGE]],
            ['unit price ₹33.33', [$this->row($s, 3, 33.33)], [], null],
            ['unit price "100."', [$this->row($s, 1, '100.')], [], null],
            ['unit price ".5"', [$this->row($s, 1, '.5')], [], null],
            ['unit price ₹33.333 (3 decimals)', [$this->row($s, 3, 33.333)], [], ['items.0.unit_price' => Limits::UNIT_PRICE_DECIMALS]],
            ['unit price "1e3" (exponent form)', [$this->row($s, 1, '1e3')], [], ['items.0.unit_price' => Limits::UNIT_PRICE_DECIMALS]],
            ['unit price "1e400" (infinite)', [$this->row($s, 1, '1e400')], [], ['items.0.unit_price' => Limits::UNIT_PRICE_TOO_LARGE]],
            ['shipping ₹99,999.99', ...$kurta(['shipping_cost' => 99999.99]), null],
            ['shipping ₹1,00,000', ...$kurta(['shipping_cost' => 100000]), null],
            ['shipping ₹1,00,000.01', ...$kurta(['shipping_cost' => 100000.01]), ['shipping_cost' => Limits::SHIPPING_TOO_LARGE]],
            ['shipping ₹10,00,000 (one extra zero)', ...$kurta(['shipping_cost' => 1000000]), ['shipping_cost' => Limits::SHIPPING_TOO_LARGE]],
            ['shipping: a 13-digit barcode', ...$kurta(['shipping_cost' => 8901234567890]), ['shipping_cost' => Limits::SHIPPING_TOO_LARGE]],
            ['shipping ₹10.005 (3 decimals)', ...$kurta(['shipping_cost' => 10.005]), ['shipping_cost' => Limits::SHIPPING_DECIMALS]],
            ['shipping "1e3" (exponent form)', ...$kurta(['shipping_cost' => '1e3']), ['shipping_cost' => Limits::SHIPPING_DECIMALS]],
            ['shipping "1e400" (infinite)', ...$kurta(['shipping_cost' => '1e400']), ['shipping_cost' => Limits::SHIPPING_TOO_LARGE]],
            ['notes: 2,000 characters', ...$kurta(['notes' => str_repeat('a', 2000)]), null],
            ['notes: 2,001 characters', ...$kurta(['notes' => str_repeat('a', 2001)]), ['notes' => Limits::NOTES_TOO_LONG]],
            ['notes: 2,000 Hindi characters (6,000 bytes)', ...$kurta(['notes' => str_repeat('न', 2000)]), null],
            ['notes: 2,001 Hindi characters', ...$kurta(['notes' => str_repeat('न', 2001)]), ['notes' => Limits::NOTES_TOO_LONG]],
            ['notes: 2,000 characters with combining marks and emoji', ...$kurta(['notes' => str_repeat('क्ष', 666) . '😀😀']), null],
            ['notes: 2,001 characters with combining marks and emoji', ...$kurta(['notes' => str_repeat('क्ष', 666) . '😀😀😀']), ['notes' => Limits::NOTES_TOO_LONG]],
        ];
    }

    public function test_typed_values_on_create(): void
    {
        foreach ($this->fieldCases() as [$label, $items, $fields, $errors]) {
            if ($errors === null) {
                $before = (int) Order::max('id');
                $this->assertAcceptedAndFits($this->postOrder($items, $fields), $this->newestOrder($before), "create: {$label}");
            } else {
                $this->assertFieldRefused(fn () => $this->postOrder($items, $fields), $errors, "create: {$label}");
            }
        }
    }

    public function test_typed_values_on_edit(): void
    {
        foreach ($this->fieldCases() as [$label, $items, $fields, $errors]) {
            $order = $this->baseOrder();
            if ($errors === null) {
                $this->assertAcceptedAndFits($this->putOrder($order, $items, $fields), $order, "edit: {$label}");
            } else {
                $this->assertFieldRefused(fn () => $this->putOrder($order, $items, $fields), $errors, "edit: {$label}");
            }
        }
    }

    public function test_an_infinite_number_in_a_raw_json_request_is_refused(): void
    {
        foreach (['unit price' => ['items.0.unit_price', Limits::UNIT_PRICE_TOO_LARGE], 'shipping' => ['shipping_cost', Limits::SHIPPING_TOO_LARGE]] as $label => [$key, $message]) {
            $payload = $this->orderPayload([$this->row($this->small, 1, $key === 'items.0.unit_price' ? '__INF__' : 100)],
                ['status' => 'confirmed', 'shipping_cost' => $key === 'shipping_cost' ? '__INF__' : 0]);
            $json = str_replace('"__INF__"', '1e400', json_encode($payload)); // json_decode turns 1e400 into INF
            $this->assertFieldRefused(fn () => $this->call('POST', $this->s() . '/orders', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json),
                [$key => $message], "raw JSON: {$label} 1e400");
            // minus infinity is not a number at all: Laravel's usual message
            $this->assertFieldRefused(fn () => $this->call('POST', $this->s() . '/orders', [], [], [], ['CONTENT_TYPE' => 'application/json'], str_replace('1e400', '-1e400', $json)),
                [$key => trans('validation.numeric', ['attribute' => $key])], "raw JSON: {$label} -1e400");
        }
    }

    public function test_cancelled_orders_are_limited_to_10000_too(): void
    {
        foreach ([10001, 2147483648] as $qty) {
            $this->assertFieldRefused(fn () => $this->postOrder([$this->row($this->small, $qty, 1)], ['status' => 'cancelled']),
                ['items.0.qty' => Limits::QTY_TOO_LARGE], "create cancelled, quantity {$qty}");
            $order = $this->baseOrder();
            $this->assertFieldRefused(fn () => $this->putOrder($order, [$this->row($this->small, $qty, 1)], ['status' => 'cancelled']),
                ['items.0.qty' => Limits::QTY_TOO_LARGE], "edit to cancelled, quantity {$qty}");
        }
        // with too little stock the quantity limit still answers first (validation runs before the stock check)
        $this->assertFieldRefused(fn () => $this->postOrder([$this->row($this->cap, 10001, 1)]), ['items.0.qty' => Limits::QTY_TOO_LARGE], 'quantity over limit and stock');
    }

    public function test_the_status_change_limits_notes_and_shows_the_message_in_the_banner(): void
    {
        $order = $this->baseOrder();
        $quick = fn (string $status, ?string $notes) => $this->patch("{$this->s()}/orders/{$order->id}/quick",
            ['status' => $status, 'payment_status' => 'paid', 'payment_method' => 'cash', 'notes' => $notes]);
        foreach ([str_repeat('a', 2001), str_repeat('न', 2001)] as $tooLong) {
            $before = $this->snapshot();
            [$response, $writes, $transactions] = $this->record(fn () => $quick('delivered', $tooLong));
            $response->assertRedirect();
            $this->assertSame(['notes' => Limits::NOTES_TOO_LONG], $this->fieldErrors());
            $this->assertSame(Limits::NOTES_TOO_LONG, session('error'), 'the order page shows the notes message in the top banner');
            $this->assertSame([[], 0], [$writes, $transactions]);
            $this->assertSame($before, $this->snapshot(), 'the order is unchanged (still confirmed)');
        }
        $quick('confirmed', str_repeat('न', 2000))->assertSessionHasNoErrors();
        $this->assertSame(str_repeat('न', 2000), $order->fresh()->notes);
        // the order page re-sends the saved notes with every status change: that keeps working
        $quick('delivered', $order->fresh()->notes)->assertSessionHasNoErrors();
        $this->assertSame('delivered', $order->fresh()->status);
    }

    // ------------------------------------------------------------------------------------------------ calculated amounts

    /** [label, items, fields, expected errors, expected banner] - each within the typed-value limits, each over one column */
    private function capacityCases(): array
    {
        $line = fn (string $what, int $n = 1) => ["items." . ($n - 1) . ".qty" => Limits::lineTooLarge($what)];
        return [
            // one line of ₹10,00,00,00,000 is over the line total AND, being the whole order, over the subtotal: both are named
            ['line total: 10,000 x ₹10,00,000', [$this->row($this->p0, 10000, 1000000)], [],
                $line('total') + [Limits::ORDER_KEY => Limits::orderTooLarge('subtotal')], 'Item 1: ' . Limits::lineTooLarge('total')],
            ['line GST: 556 x ₹10,00,000 at 18 %', [$this->row($this->p18, 556, 1000000)], [], $line('GST'), 'Item 1: ' . Limits::lineTooLarge('GST')],
            ['line discount: flat ₹10,00,00,000 on 101 x ₹10,00,000', [$this->row($this->p0, 101, 1000000, 'flat', 100000000)], [], $line('discount'),
                'Item 1: ' . Limits::lineTooLarge('discount')],
            ['line discount: 100 % of 101 x ₹10,00,000', [$this->row($this->p0, 101, 1000000, 'percent', 100)], [], $line('discount'), 'Item 1: ' . Limits::lineTooLarge('discount')],
            ['the second line\'s GST', [$this->row($this->small, 1, 100), $this->row($this->p18, 556, 1000000)], [], $line('GST', 2), 'Item 2: ' . Limits::lineTooLarge('GST')],
            ['subtotal: 2 x (5,000 x ₹10,00,000)', [$this->row($this->p0, 5000, 1000000), $this->row($this->p0, 5000, 1000000)], [],
                [Limits::ORDER_KEY => Limits::orderTooLarge('subtotal')], Limits::orderTooLarge('subtotal')],
            ['order discount: flat ₹10,00,00,000', [$this->row($this->p0, 9999, 1000000)], ['discount_type' => 'flat', 'discount_value' => 100000000],
                [Limits::ORDER_KEY => Limits::orderTooLarge('discount')], Limits::orderTooLarge('discount')],
            ['total: 16 lines of 555 x ₹10,00,000 at 18 %', array_fill(0, 16, $this->row($this->p18, 555, 1000000)), [],
                [Limits::ORDER_KEY => Limits::orderTooLarge('total')], Limits::orderTooLarge('total')],
            ['total: subtotal ₹9,99,99,50,000 + shipping ₹50,000', [$this->row($this->p0, 9999, 1000000), $this->row($this->small, 1, 950000)], ['shipping_cost' => 50000],
                [Limits::ORDER_KEY => Limits::orderTooLarge('total')], Limits::orderTooLarge('total')],
        ];
    }

    public function test_every_calculated_amount_over_its_column_is_refused_on_create(): void
    {
        foreach ($this->capacityCases() as [$label, $items, $fields, $errors, $banner]) {
            $this->assertCapacityRefused(fn () => $this->postOrder($items, $fields), $errors, $banner, "create: {$label}");
        }
    }

    public function test_every_calculated_amount_over_its_column_is_refused_on_edit(): void
    {
        foreach ($this->capacityCases() as [$label, $items, $fields, $errors, $banner]) {
            $order = $this->baseOrder();
            $this->assertCapacityRefused(fn () => $this->putOrder($order, $items, $fields), $errors, $banner, "edit: {$label}");
        }
    }

    public function test_gst_included_prices_have_the_same_line_gst_capacity(): void
    {
        $this->store->setSetting('prices_include_tax', '1');
        $this->assertCapacityRefused(fn () => $this->postOrder([$this->row($this->p18, 656, 1000000)]),
            ['items.0.qty' => Limits::lineTooLarge('GST')], 'Item 1: ' . Limits::lineTooLarge('GST'), 'GST included: 656 x ₹10,00,000');
        $before = (int) Order::max('id');
        $this->assertAcceptedAndFits($this->postOrder([$this->row($this->p18, 655, 1000000)]), $order = $this->newestOrder($before), 'GST included: 655 x ₹10,00,000');
        $this->assertSame(99915254.24, (float) $order->items()->value('tax_amount'));
    }

    public function test_amounts_just_inside_their_columns_are_accepted_on_create_and_edit(): void
    {
        $cases = [
            ['line total ₹9,99,90,00,000', [$this->row($this->p0, 9999, 1000000)], [], 'subtotal', 9999000000.0],
            ['line GST ₹9,99,00,000', [$this->row($this->p18, 555, 1000000)], [], 'tax_total', 99900000.0],
            ['line discount ₹9,99,99,999.99', [$this->row($this->p0, 101, 1000000, 'flat', 99999999.99)], [], 'subtotal', 1000000.01],
            ['subtotal ₹9,99,80,00,000', [$this->row($this->p0, 4999, 1000000), $this->row($this->p0, 4999, 1000000)], [], 'subtotal', 9998000000.0],
            ['order discount ₹9,99,99,999.99', [$this->row($this->p0, 9999, 1000000)], ['discount_type' => 'flat', 'discount_value' => 99999999.99], 'discount_amount', 99999999.99],
            ['total: 15 lines of 555 x ₹10,00,000 at 18 %', array_fill(0, 15, $this->row($this->p18, 555, 1000000)), [], 'total', 9823500000.0],
            ['total exactly ₹9,99,99,99,999.99', [$this->row($this->p0, 9999, 1000000), $this->row($this->small, 1, 950000)], ['shipping_cost' => 49999.99], 'total', 9999999999.99],
        ];
        foreach ($cases as [$label, $items, $fields, $column, $expected]) {
            $before = (int) Order::max('id');
            $this->assertAcceptedAndFits($this->postOrder($items, $fields), $created = $this->newestOrder($before), "create: {$label}");
            $this->assertSame($expected, (float) $created->fresh()->$column, "create: {$label}: {$column}");
            $order = $this->baseOrder();
            $this->assertAcceptedAndFits($this->putOrder($order, $items, $fields), $order, "edit: {$label}");
            $this->assertSame($expected, (float) $order->fresh()->$column, "edit: {$label}: {$column}");
        }
    }

    public function test_a_capacity_refusal_rolls_back_everything_the_request_wrote(): void
    {
        // H2: GST is charged after the order discount, so the line must overflow even with the 10 % coupon below:
        // 618 x ₹10,00,000 at 18 % -> GST 11,12,40,000 without it, 10,01,16,000 with it (both over 9,99,99,999.99;
        // 556 units, used before H2, give 9,00,72,000 with the coupon, which fits)
        $over = [$this->row($this->p18, 618, 1000000)];
        $banner = 'Item 1: ' . Limits::lineTooLarge('GST');
        $errors = ['items.0.qty' => Limits::lineTooLarge('GST')];
        // create: a quick-add customer (written before the totals) is rolled back
        $this->assertCapacityRefused(fn () => $this->post($this->s() . '/orders', array_merge($this->orderPayload($over, ['status' => 'delivered']),
            ['customer_id' => null, 'new_customer' => ['name' => 'Walk-in Meera', 'whatsapp' => '+919812345678']])), $errors, $banner, 'create with a quick-add customer');
        $this->assertSame(0, Customer::where('name', 'Walk-in Meera')->count());
        // create: a coupon is not redeemed, stock does not move
        $coupon = $this->coupon('PCT10');
        $this->assertCapacityRefused(fn () => $this->postOrder($over, ['status' => 'delivered', 'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10]),
            $errors, $banner, 'create with a coupon, delivered');
        $this->assertSame(0, (int) $coupon->fresh()->times_redeemed);
        // edit a delivered order: its stock is put back during the edit - rolled back
        $delivered = $this->createOrder([$this->row($this->small, 2, 100)], ['status' => 'delivered']);
        $this->assertSame(999998, $this->small->fresh()->stock_qty);
        $this->assertCapacityRefused(fn () => $this->putOrder($delivered, $over, ['status' => 'delivered']), $errors, $banner, 'edit a delivered order');
        $this->assertSame(999998, $this->small->fresh()->stock_qty);
        // edit an order with a coupon: removing it releases the coupon during the edit - rolled back; keeping it: unchanged
        $withCoupon = $this->createOrder([$this->row($this->small, 2, 100)], ['status' => 'confirmed', 'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10]);
        $this->assertCapacityRefused(fn () => $this->putOrder($withCoupon, $over, ['coupon_code' => null]), $errors, $banner, 'edit removing the coupon');
        $this->assertCapacityRefused(fn () => $this->putOrder($withCoupon, $over, ['coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10]),
            $errors, $banner, 'edit keeping the coupon');
        $this->assertSame([1, $withCoupon->id], [(int) $coupon->fresh()->times_redeemed, CouponIssuance::where('coupon_id', $coupon->id)->value('used_order_id')]);
    }

    public function test_the_capacity_check_also_covers_amounts_the_form_cannot_reach(): void
    {
        $fits = ['subtotal' => 100, 'discount_value' => 0, 'discount_amount' => 0, 'tax_total' => 18, 'shipping_cost' => 0, 'total' => 118];
        $line = ['line_total' => 100, 'tax_amount' => 18, 'line_discount_amount' => 0, 'line_discount_value' => 0, 'unit_price' => 100, 'qty' => 1];
        $this->assertNull(Limits::capacityRefusal([$line], $fits));
        $atCapacity = ['subtotal' => 9999999999.99, 'discount_value' => 99999999.99, 'discount_amount' => 9999999999.99, 'tax_total' => 9999999999.99,
            'shipping_cost' => 9999999999.99, 'total' => 9999999999.99];
        $lineAtCapacity = ['line_total' => 9999999999.99, 'tax_amount' => 99999999.99, 'line_discount_amount' => 99999999.99, 'line_discount_value' => 99999999.99,
            'unit_price' => 99999999.99, 'qty' => 2147483647];
        $this->assertNull(Limits::capacityRefusal([$lineAtCapacity], $atCapacity), 'exactly at every capacity: fits');
        $order = fn (array $over) => Limits::capacityRefusal([$line], array_merge($fits, $over));
        $this->assertSame([Limits::ORDER_KEY => Limits::orderTooLarge('discount')], $order(['discount_amount' => 10000000000])['errors']);
        $this->assertSame([Limits::ORDER_KEY => Limits::orderTooLarge('total')], $order(['tax_total' => 10000000000])['errors']);
        $this->assertSame([Limits::ORDER_KEY => Limits::orderTooLarge('total')], $order(['shipping_cost' => 10000000000])['errors']);
        $oneLine = fn (array $over) => Limits::capacityRefusal([array_merge($line, $over)], $fits);
        foreach ([['unit_price' => 100000000], ['qty' => 3000000000], ['line_total' => INF], ['line_total' => NAN], ['tax_amount' => -INF]] as $over) {
            $refusal = $oneLine($over);
            $this->assertSame(['items.0.qty' => Limits::lineTooLarge(array_key_first($over) === 'tax_amount' ? 'GST' : 'total')], $refusal['errors'], json_encode(array_keys($over)));
        }
        $this->assertSame('Item 1: ' . Limits::lineTooLarge('total'), $oneLine(['qty' => 3000000000])['banner']);
    }

    // ------------------------------------------------------------------------------------------------ the form, H1

    public function test_the_order_form_receives_the_limits_from_the_server(): void
    {
        $expected = ['unit_price_max' => 1000000, 'shipping_max' => 100000, 'qty_max' => 10000, 'notes_max' => 2000];
        $this->assertSame($expected, Limits::forForm());
        $create = $this->get($this->s() . '/orders/create')->assertOk()->viewData('page')['props'];
        $this->assertSame($expected, $create['limits'], 'create page');
        $order = $this->baseOrder();
        $edit = $this->get("{$this->s()}/orders/{$order->id}/edit")->assertOk()->viewData('page')['props'];
        $this->assertSame($expected, $edit['limits'], 'edit page');
    }

    public function test_h1_discount_limits_still_answer_first_and_unchanged(): void
    {
        $this->assertFieldRefused(fn () => $this->postOrder([$this->row($this->p0, 1, 1000000, 'flat', 1000000.01)]),
            ['items.0.line_discount_value' => DiscountLimits::lineAmountExceeded(1000000)], 'H1: a line discount over a ₹10,00,000 line');
        $this->assertFieldRefused(fn () => $this->postOrder([$this->row($this->p0, 1, 1000000, 'flat', 1e17)]),
            ['items.0.line_discount_value' => DiscountLimits::lineAmountExceeded(1000000)], 'H1: a crafted flat 10^17');
        $this->assertFieldRefused(fn () => $this->postOrder([$this->row($this->p0, 1, 1000000)], ['discount_type' => 'percent', 'discount_value' => 150]),
            ['discount_value' => DiscountLimits::ORDER_PERCENT], 'H1: an order discount of 150 %');
    }
}
