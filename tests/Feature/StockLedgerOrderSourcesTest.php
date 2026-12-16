<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P1 stock ledger, order sources: order created as delivered (S10), order edit (S11) with the net-change rule (D2),
 * quick status change (S12) and order delete (S13). Only delivered orders move stock; the ledger records exactly
 * what moveStock() did, per stock row.
 */
class StockLedgerOrderSourcesTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // WhatsApp off whatever the developer's .env holds: with real META_* keys the automatic sending (AutoSend, after
        // the commit) reads the store's settings - an extra statement the ledger-order checks do not expect
        config(['services.meta.app_id' => null, 'services.meta.app_secret' => null, 'services.meta.config_id' => null]);
        $this->setUpLedgerFixtures();
    }

    private function edit(Order $order, array $items, array $over = [])
    {
        return $this->put($this->s() . "/orders/{$order->id}", $this->orderPayload($items, $over));
    }

    public function test_a_delivered_order_records_one_sale_per_stock_row_with_the_order_reference(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)]);

        $this->assertSame([['sale', -2, 48]], $this->ledgerOf($this->shirt));
        $this->assertSame([['sale', -1, 19]], $this->ledgerOf($this->red));
        foreach (StockMovement::all() as $m) {
            $this->assertSame([$order->id, $order->order_number, $this->owner->id], [(int) $m->order_id, $m->reference_label, (int) $m->user_id]);
        }
        $this->assertSame([], $this->ledgerOf($this->saree), 'never the variable product itself');
    }

    public function test_confirmed_draft_and_cancelled_orders_record_nothing(): void
    {
        foreach (['confirmed', 'draft', 'cancelled'] as $status) {
            $this->createOrder([$this->line($this->shirt, 1), $this->line($this->saree, 1, $this->blue)], ['status' => $status]);
        }
        $this->assertSame(0, StockMovement::count());
    }

    public function test_two_lines_of_the_same_variant_give_one_row(): void
    {
        $this->createOrder([$this->line($this->saree, 1, $this->red), $this->line($this->saree, 2, $this->red)]);
        $this->assertSame([['sale', -3, 17]], $this->ledgerOf($this->red));
    }

    public function test_editing_a_delivered_order_records_only_the_net_change(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)]);
        $this->edit($order, [$this->line($this->shirt, 3), $this->line($this->saree, 1, $this->red)])->assertSessionHasNoErrors();

        $this->assertSame([['sale', -2, 48], ['order_edit', -1, 47]], $this->ledgerOf($this->shirt), 'not a +2 revert and a -3 re-apply');
        $this->assertSame([['sale', -1, 19]], $this->ledgerOf($this->red), 'unchanged line: nothing new');
        $this->assertChains($this->shirt, 50);
    }

    public function test_swapping_a_variant_on_a_delivered_order_records_both_sides(): void
    {
        $order = $this->createOrder([$this->line($this->saree, 1, $this->red)]);
        $this->edit($order, [$this->line($this->saree, 1, $this->blue)])->assertSessionHasNoErrors();

        $this->assertSame([['sale', -1, 19], ['order_edit', 1, 20]], $this->ledgerOf($this->red));
        $this->assertSame([['order_edit', -1, 19]], $this->ledgerOf($this->blue));
    }

    public function test_a_notes_only_edit_of_a_delivered_order_records_nothing(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)]);
        $before = StockMovement::count();
        $this->edit($order, [$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)], ['notes' => 'gift wrap'])->assertSessionHasNoErrors();

        $this->assertSame($before, StockMovement::count());
        $this->assertSame('gift wrap', $order->fresh()->notes);
    }

    public function test_status_changes_through_the_edit_form_record_reversal_and_sale(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)]);
        $this->edit($order, [$this->line($this->shirt, 2)], ['status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->edit($order, [$this->line($this->shirt, 4)], ['status' => 'delivered'])->assertSessionHasNoErrors();

        $this->assertSame([['sale', -2, 48], ['sale_reversal', 2, 50], ['sale', -4, 46]], $this->ledgerOf($this->shirt));
    }

    public function test_quick_deliver_and_quick_undo_record_sale_and_reversal(): void
    {
        $order = $this->createOrder([$this->line($this->cap, 3), $this->line($this->saree, 2, $this->green)], ['status' => 'confirmed']);
        $this->quick($order, 'delivered')->assertSessionHas('success');
        $this->quick($order, 'confirmed')->assertSessionHas('success');

        $this->assertSame([['sale', -3, 7], ['sale_reversal', 3, 10]], $this->ledgerOf($this->cap));
        $this->assertSame([['sale', -2, 18], ['sale_reversal', 2, 20]], $this->ledgerOf($this->green));
    }

    public function test_quick_cancelling_a_confirmed_order_records_nothing(): void
    {
        $order = $this->createOrder([$this->line($this->cap, 3)], ['status' => 'confirmed']);
        $this->quick($order, 'cancelled')->assertSessionHas('success');
        $this->assertSame(0, StockMovement::count());
    }

    public function test_deleting_a_delivered_order_records_the_reversal_and_its_rows_keep_the_order_number(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)]);
        $this->delete($this->s() . "/orders/{$order->id}")->assertSessionHas('success');

        $this->assertSame([['sale', -2, 48], ['sale_reversal', 2, 50]], $this->ledgerOf($this->shirt));
        $this->assertSame([['sale', -1, 19], ['sale_reversal', 1, 20]], $this->ledgerOf($this->red));
        $rows = StockMovement::where('reference_label', $order->order_number)->get();
        $this->assertCount(4, $rows);
        $this->assertTrue($rows->every(fn ($m) => $m->order_id === null), 'order_id set to NULL with the order; the label stays');
    }

    public function test_deleting_a_confirmed_order_records_nothing(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed']);
        $this->delete($this->s() . "/orders/{$order->id}")->assertSessionHas('success');
        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_reversal_on_an_archived_product_is_recorded(): void
    {
        $order = $this->createOrder([$this->line($this->cap, 4)]);
        $this->delete($this->s() . "/products/{$this->cap->id}")->assertSessionHas('success'); // has an order: archived
        $this->delete($this->s() . "/orders/{$order->id}")->assertSessionHas('success');

        $cap = Product::withTrashed()->find($this->cap->id);
        $this->assertTrue($cap->trashed());
        $this->assertSame(10, (int) $cap->stock_qty);
        $this->assertSame([['sale', -4, 6], ['sale_reversal', 4, 10]], $this->ledgerOf($cap));
    }

    public function test_a_variable_line_without_a_variant_moves_no_stock_and_records_nothing(): void
    {
        $order = $this->createOrder([$this->line($this->saree, 1, $this->blue)]);
        OrderItem::where('order_id', $order->id)->update(['variant_id' => null]); // e.g. a line whose variant no longer exists
        $before = StockMovement::count();
        $this->delete($this->s() . "/orders/{$order->id}")->assertSessionHas('success', fn ($m) => str_contains($m, "wasn't adjusted"));

        $this->assertSame($before, StockMovement::count());
        $this->assertSame([], $this->ledgerOf($this->saree));
    }

    public function test_refused_orders_record_nothing(): void
    {
        $this->post($this->s() . '/orders', $this->orderPayload([$this->line($this->cap, 999)]))->assertSessionHasErrors('items.0.qty');
        $this->post($this->s() . '/orders', $this->orderPayload([$this->line($this->shirt, 1)], ['coupon_code' => 'NOPE']))->assertSessionHasErrors('coupon_code');
        $order = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']);
        $this->edit($order, [$this->line($this->cap, 999)])->assertSessionHasErrors('items.0.qty');

        $this->assertSame(0, StockMovement::count());
        $this->assertSame([50, 10], [(int) $this->shirt->fresh()->stock_qty, (int) $this->cap->fresh()->stock_qty]);
    }

    /** The SQL statements of the first transaction $action opens (BEGIN .. COMMIT). */
    private function transactionStatements(callable $action): array
    {
        $log = [];
        Event::listen(TransactionBeginning::class, function () use (&$log) { $log[] = 'BEGIN'; });
        Event::listen(TransactionCommitted::class, function () use (&$log) { $log[] = 'COMMIT'; });
        DB::listen(function (QueryExecuted $q) use (&$log) { $log[] = $q->sql; });
        $action();

        $start = array_search('BEGIN', $log, true);
        $this->assertNotFalse($start, 'the operation runs in a transaction');
        $statements = [];
        for ($i = $start + 1; $i < count($log) && $log[$i] !== 'COMMIT'; $i++) {
            $statements[] = $log[$i];
        }

        return $statements;
    }

    public static function orderFlows(): array
    {
        return ['create delivered' => ['create'], 'edit delivered' => ['edit'], 'quick deliver' => ['quick'], 'delete delivered' => ['delete']];
    }

    /**
     * Option B (MySQL test L5-c): the ledger rows are written as the LAST statements of every order transaction -
     * after the customer stats, the coupons and, for a delete, the order row itself - so the ledger never lengthens
     * the time between the order's existing locks. For a delete the reversal keeps the order number, order_id NULL.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orderFlows')]
    public function test_ledger_rows_are_the_last_writes_of_each_order_transaction(string $flow): void
    {
        $delivered = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)]);
        $confirmed = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']);

        $sql = $this->transactionStatements(fn () => match ($flow) {
            'create' => $this->post($this->s() . '/orders', $this->orderPayload([$this->line($this->shirt, 1), $this->line($this->saree, 1, $this->blue)]))->assertSessionHasNoErrors(),
            'edit' => $this->edit($delivered, [$this->line($this->shirt, 3), $this->line($this->saree, 1, $this->red)])->assertSessionHasNoErrors(),
            'quick' => $this->quick($confirmed, 'delivered')->assertSessionHas('success'),
            'delete' => $this->delete($this->s() . "/orders/{$delivered->id}")->assertSessionHas('success'),
        });

        $isLedger = fn ($s) => str_starts_with($s, 'insert into "stock_movements"');
        $first = collect($sql)->search($isLedger);
        $this->assertNotFalse($first, "a ledger row was written\n" . implode("\n", $sql));
        $this->assertTrue(collect(array_slice($sql, $first))->every($isLedger), "only ledger inserts after the first one\n" . implode("\n", $sql));
        $stats = collect($sql)->search(fn ($s) => str_contains($s, 'from "orders" where "orders"."customer_id" = ?'));
        $this->assertNotFalse($stats);
        $this->assertLessThan($first, $stats, 'customer stats are computed before the ledger rows');
        if ($flow === 'delete') {
            $this->assertLessThan($first, collect($sql)->search(fn ($s) => str_starts_with($s, 'delete from "orders"')), 'the order row is deleted first');
            $this->assertSame(0, StockMovement::where('type', 'sale_reversal')->whereNotNull('order_id')->count());
            $this->assertSame(2, StockMovement::where('type', 'sale_reversal')->where('reference_label', $delivered->order_number)->count());
        }
    }

    /** Runs $request while every stock_movements insert fails (the insert happens inside the stock transaction). */
    private function withFailingLedgerInsert(callable $request): void
    {
        StockMovement::creating(function () { throw new RuntimeException('ledger insert failed'); });
        try {
            $request();
        } finally {
            StockMovement::flushEventListeners();
            StockMovement::clearBootedModels(); // re-registers the model's own listeners on next use
        }
    }

    public function test_a_failing_ledger_insert_rolls_back_the_order_and_its_stock_change(): void
    {
        $ordersBefore = Order::count();
        $this->withFailingLedgerInsert(fn () => $this->post($this->s() . '/orders', $this->orderPayload([$this->line($this->shirt, 2)]))->assertStatus(500));

        $this->assertSame($ordersBefore, Order::count(), 'no order was created');
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_failing_ledger_insert_rolls_back_an_order_delete_and_a_quick_undo(): void
    {
        $order = $this->createOrder([$this->line($this->cap, 2)]);   // 10 -> 8, one sale row

        $this->withFailingLedgerInsert(fn () => $this->delete($this->s() . "/orders/{$order->id}")->assertStatus(500));
        $this->withFailingLedgerInsert(fn () => $this->quick($order, 'confirmed')->assertStatus(500));

        $this->assertNotNull($order->fresh(), 'the order still exists');
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame(8, (int) $this->cap->fresh()->stock_qty, 'stock still taken by the delivered order');
        $this->assertSame([['sale', -2, 8]], $this->ledgerOf($this->cap), 'only the committed sale');
    }
}
