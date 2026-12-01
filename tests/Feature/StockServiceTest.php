<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P1 stock ledger: App\Services\StockService itself - what a recorded row contains, when nothing is written,
 * the transaction guard, the atomic write kept by applyChange() (incl. archived products), the net-change helpers
 * used by the order flows, the snapshots, and the foreign-key behaviour of stock_movements.
 */
class StockServiceTest extends TestCase
{
    use StockLedgerFixtures;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->stock = app(StockService::class);
    }

    private function purchaseRow(): Purchase
    {
        return Purchase::create(['store_id' => $this->store->id, 'recorded_by' => $this->owner->id, 'supplier' => 'S',
            'purchase_date' => now()->toDateString(), 'subtotal' => 0, 'gst_amount' => 0, 'total' => 0]);
    }

    public function test_a_recorded_row_holds_the_stock_row_the_change_the_balance_the_reference_and_the_actor(): void
    {
        $order = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']); // no stock moved
        $m = DB::transaction(fn () => $this->stock->record($this->shirt, 50, 47, StockService::SALE, ['order' => $order]));

        $this->assertSame([
            'store_id' => $this->store->id, 'product_id' => $this->shirt->id, 'variant_id' => null, 'variant_label' => null,
            'type' => 'sale', 'quantity_change' => -3, 'balance_after' => 47, 'reason' => null, 'note' => null,
            'order_id' => $order->id, 'purchase_id' => null, 'reference_label' => $order->order_number,
            'user_id' => $this->owner->id, 'user_name' => 'Ledger Owner',
        ], collect(StockMovement::findOrFail($m->id)->getAttributes())->except(['id', 'created_at'])->map(fn ($v, $k) => in_array($k, ['quantity_change', 'balance_after', 'store_id', 'product_id', 'order_id', 'user_id'], true) && $v !== null ? (int) $v : $v)->all());
        $this->assertNotNull($m->created_at);
    }

    public function test_a_variant_row_keeps_the_variant_label_and_a_purchase_reference(): void
    {
        $purchase = $this->purchaseRow();
        $m = DB::transaction(fn () => $this->stock->record($this->red, 20, 25, StockService::PURCHASE, ['purchase' => $purchase, 'reason' => 'r', 'note' => 'n']));

        $this->assertSame([$this->saree->id, $this->red->id, 'Color: Red, Size: M', 5, 25, $purchase->id, "Purchase #{$purchase->id}", 'r', 'n'],
            [(int) $m->product_id, (int) $m->variant_id, $m->variant_label, $m->quantity_change, $m->balance_after, (int) $m->purchase_id, $m->reference_label, $m->reason, $m->note]);
    }

    public function test_nothing_is_written_when_the_stock_did_not_change(): void
    {
        $this->assertNull(DB::transaction(fn () => $this->stock->record($this->shirt, 5, 5, StockService::SALE)));
        $this->assertSame(0, StockMovement::count());
    }

    public function test_recording_outside_a_transaction_is_refused_and_writes_nothing(): void
    {
        try {
            $this->stock->record($this->shirt, 50, 49, StockService::SALE);
            $this->fail('expected a LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('inside the transaction', $e->getMessage());
        }
        try {
            $this->stock->applyChange(Product::class, $this->shirt->id, 1, StockService::PURCHASE_EDIT);
            $this->fail('expected a LogicException');
        } catch (LogicException) {
        }
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty);
    }

    public function test_apply_change_keeps_the_atomic_update_and_records_the_applied_change(): void
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
        $applied = DB::transaction(fn () => [
            $this->stock->applyChange(ProductVariant::class, $this->red->id, 3, StockService::PURCHASE_EDIT),
            $this->stock->applyChange(Product::class, $this->shirt->id, -4, StockService::PURCHASE_EDIT),
        ]);

        $this->assertSame([3, -4], $applied);
        $this->assertTrue(collect($sql)->contains(fn ($s) => str_starts_with($s, 'update "product_variants" set "stock_qty" = "stock_qty" + 3')), implode("\n", $sql));
        $this->assertTrue(collect($sql)->contains(fn ($s) => str_starts_with($s, 'update "products" set "stock_qty" = "stock_qty" - 4')), implode("\n", $sql));
        $this->assertSame([['purchase_edit', 3, 23]], $this->ledgerOf($this->red));
        $this->assertSame([['purchase_edit', -4, 46]], $this->ledgerOf($this->shirt));
    }

    public function test_apply_change_reaches_an_archived_product(): void
    {
        $this->shirt->delete(); // archive (soft delete)
        $this->assertFalse(Product::whereKey($this->shirt->id)->exists(), 'the default query hides archived products');

        DB::transaction(fn () => $this->stock->applyChange(Product::class, $this->shirt->id, 2, StockService::PURCHASE_EDIT));

        $this->assertSame(52, (int) Product::withTrashed()->find($this->shirt->id)->stock_qty);
        $this->assertSame([['purchase_edit', 2, 52]], $this->ledgerOf(Product::withTrashed()->find($this->shirt->id)));
    }

    public function test_apply_change_on_a_missing_row_or_zero_does_nothing(): void
    {
        DB::transaction(function () {
            $this->assertSame(0, $this->stock->applyChange(ProductVariant::class, 999999, 5, StockService::PURCHASE_EDIT));
            $this->assertSame(0, $this->stock->applyChange(Product::class, $this->shirt->id, 0, StockService::PURCHASE_EDIT));
        });
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty);
    }

    public function test_snapshot_and_record_changes_write_one_net_row_per_changed_stock_row(): void
    {
        $written = DB::transaction(function () {
            $locked = [
                'products' => Product::whereIn('id', [$this->shirt->id, $this->cap->id, $this->saree->id])->orderBy('id')->get()->keyBy('id'),
                'variants' => ProductVariant::whereIn('id', [$this->red->id, $this->blue->id])->orderBy('id')->get()->keyBy('id'),
            ];
            $before = $this->stock->snapshot($locked);
            $locked['products'][$this->shirt->id]->stock_qty -= 2;
            $locked['variants'][$this->red->id]->stock_qty += 1;   // +1 then -1: net zero
            $locked['variants'][$this->red->id]->stock_qty -= 1;
            $locked['variants'][$this->blue->id]->stock_qty -= 3;
            foreach ([...$locked['products'], ...$locked['variants']] as $row) $row->save();

            return $this->stock->recordChanges($locked, $before, StockService::ORDER_EDIT);
        });

        $this->assertSame(2, $written);
        $this->assertSame([['order_edit', -2, 48]], $this->ledgerOf($this->shirt));
        $this->assertSame([], $this->ledgerOf($this->red), 'net zero: no row');
        $this->assertSame([['order_edit', -3, 17]], $this->ledgerOf($this->blue));
        $this->assertSame([], $this->ledgerOf($this->cap));
    }

    public function test_the_user_name_snapshot_survives_the_user_being_deleted(): void
    {
        $clerk = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Temporary Clerk', 'email' => 'clerk@test.local', 'password' => 'password']);
        $m = DB::transaction(fn () => $this->stock->record($this->cap, 10, 12, StockService::MANUAL_INCREASE, ['user' => $clerk]));
        $clerk->delete();

        $m = StockMovement::findOrFail($m->id);
        $this->assertSame('Temporary Clerk', $m->user_name);
        $this->assertSame($clerk->id, (int) $m->user_id, 'no foreign key on user_id: the id stays as recorded');
    }

    public function test_movements_cannot_be_changed_through_the_model(): void
    {
        $m = DB::transaction(fn () => $this->stock->record($this->cap, 10, 9, StockService::MANUAL_DECREASE));
        $this->expectException(LogicException::class);
        $m->update(['note' => 'edited']);
    }

    public function test_foreign_keys_cascade_with_the_product_and_set_variant_order_and_purchase_to_null(): void
    {
        $order = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']);
        $purchase = $this->purchaseRow();
        $temp = $this->product(['name' => 'Temp', 'sku' => 'TEMP', 'stock_qty' => 4]);
        DB::transaction(function () use ($order, $purchase, $temp) {
            $this->stock->record($temp, 4, 6, StockService::MANUAL_INCREASE);
            $this->stock->record($this->green, 20, 21, StockService::MANUAL_INCREASE);
            $this->stock->record($this->shirt, 50, 49, StockService::SALE, ['order' => $order]);
            $this->stock->record($this->cap, 10, 11, StockService::PURCHASE, ['purchase' => $purchase]);
        });

        $temp->forceDelete();
        $this->green->delete();
        Order::whereKey($order->id)->forceDelete(); // Orders audit M4: delete() is a soft delete now - this checks the FK on a real row delete
        $purchase->delete();

        $this->assertSame(0, StockMovement::where('product_id', $temp->id)->count(), 'product deleted: its rows go with it (D9)');
        $green = StockMovement::where('variant_label', 'Color: Green, Size: L')->sole();
        $this->assertNull($green->variant_id);
        $sale = StockMovement::where('reference_label', $order->order_number)->sole();
        $this->assertNull($sale->order_id);
        $bought = StockMovement::where('reference_label', "Purchase #{$purchase->id}")->sole();
        $this->assertNull($bought->purchase_id);
    }
}
