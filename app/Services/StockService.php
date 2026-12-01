<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The stock movement history (ledger). Every flow that changes stock records the change here, inside the same
 * transaction, so a stock change and its history row are committed or rolled back together.
 *
 * Rules:
 *  - The caller keeps its own stock rules and arithmetic; this service never decides, clamps or refuses a change.
 *  - The caller already holds the row lock (Issue #5 order: store row -> products ascending -> variants ascending).
 *    This service takes no lock of its own; applyChange() re-reads a row the caller has ALREADY locked with a locking
 *    read, because under REPEATABLE READ a plain SELECT may return an older snapshot than the locked row.
 *  - Only actual, non-zero changes are recorded: quantity_change = after - before, balance_after = after.
 */
class StockService
{
    public const OPENING_BALANCE = 'opening_balance';   // migration 2024_01_01_000039
    public const INITIAL_STOCK = 'initial_stock';       // product / variant created with stock (product form)
    public const IMPORT = 'import';                     // product / variant created with stock by the CSV import
    public const PRODUCT_EDIT = 'product_edit';         // stock field of the product edit form (C3)
    public const MANUAL_INCREASE = 'manual_increase';   // Adjust Stock
    public const MANUAL_DECREASE = 'manual_decrease';   // Adjust Stock
    public const PURCHASE = 'purchase';                 // purchase bill line (new or existing product)
    public const PURCHASE_EDIT = 'purchase_edit';       // quantity of a saved purchase line changed
    public const SALE = 'sale';                         // order delivered
    public const SALE_REVERSAL = 'sale_reversal';       // delivered order undone / changed to another status / deleted
    public const ORDER_EDIT = 'order_edit';             // delivered order edited and still delivered: net change (D2)

    /**
     * Record a change the caller has ALREADY applied to $row (before -> after). Nothing is written when the stock did
     * not change.
     *
     * @param array{order?: \App\Models\Order, purchase?: \App\Models\Purchase, reference?: string, reason?: ?string, note?: ?string, user?: ?\App\Models\User} $context
     */
    public function record(Product|ProductVariant $row, int $before, int $after, string $type, array $context = []): ?StockMovement
    {
        if ($before === $after) {
            return null;
        }
        $this->assertInTransaction();

        $isVariant = $row instanceof ProductVariant;
        $user = array_key_exists('user', $context) ? $context['user'] : auth()->user();
        $order = $context['order'] ?? null;
        $purchase = $context['purchase'] ?? null;

        return StockMovement::create([
            'store_id' => (int) $row->store_id,
            'product_id' => $isVariant ? (int) $row->product_id : (int) $row->id,
            'variant_id' => $isVariant ? (int) $row->id : null,
            'variant_label' => $isVariant ? ($row->getAttributeLabel() ?: null) : null,
            'type' => $type,
            'quantity_change' => $after - $before,
            'balance_after' => $after,
            'reason' => $context['reason'] ?? null,
            'note' => $context['note'] ?? null,
            'order_id' => $order?->id,
            'purchase_id' => $purchase?->id,
            'reference_label' => $order ? $order->order_number : ($purchase ? 'Purchase #' . $purchase->id : ($context['reference'] ?? null)),
            'user_id' => $user?->id,
            'user_name' => $user?->name,
        ]);
    }

    /**
     * Change the stock of a row the caller has ALREADY locked by $delta and record it. The stock is written with the
     * same atomic UPDATE as before (stock_qty = stock_qty +/- N). Archived products are included (withTrashed), so a
     * purchase line of an archived product moves its stock too (D3). Returns the change applied (0 = row missing).
     *
     * @param class-string<Product|ProductVariant> $model
     */
    public function applyChange(string $model, int $id, int $delta, string $type, array $context = []): int
    {
        if ($delta === 0) {
            return 0;
        }
        $this->assertInTransaction();

        $query = fn () => $model === Product::class ? Product::withTrashed() : $model::query();
        $row = $query()->whereKey($id)->lockForUpdate()->first(); // already locked by the caller: no new lock
        if (!$row) {
            return 0;
        }

        $before = (int) $row->stock_qty;
        $delta > 0
            ? $query()->whereKey($id)->increment('stock_qty', $delta)
            : $query()->whereKey($id)->decrement('stock_qty', -$delta);
        $this->record($row, $before, $before + $delta, $type, $context);

        return $delta;
    }

    /**
     * Stock of the rows an order operation has locked (OrderController::lockStockRows() result), taken before the
     * operation moves stock: ['p:{id}' => qty, 'v:{id}' => qty].
     *
     * @param array{products?: iterable<Product>, variants?: iterable<ProductVariant>} $locked
     */
    public function snapshot(array $locked): array
    {
        $values = [];
        foreach ($locked['products'] ?? [] as $product) {
            $values['p:' . $product->id] = (int) $product->stock_qty;
        }
        foreach ($locked['variants'] ?? [] as $variant) {
            $values['v:' . $variant->id] = (int) $variant->stock_qty;
        }

        return $values;
    }

    /**
     * One row per locked stock row whose stock now differs from the snapshot: the NET change of the whole operation
     * (D2: a delivered order that is edited records only the difference, not the revert and the re-apply).
     * Products first, then variants, each ascending (the lock order). Returns the number of rows written.
     */
    public function recordChanges(array $locked, array $before, string $type, array $context = []): int
    {
        $written = 0;
        foreach ([['p:', $locked['products'] ?? []], ['v:', $locked['variants'] ?? []]] as [$prefix, $rows]) {
            foreach ($rows as $row) {
                $key = $prefix . $row->id;
                if (array_key_exists($key, $before) && $this->record($row, $before[$key], (int) $row->stock_qty, $type, $context)) {
                    $written++;
                }
            }
        }

        return $written;
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Stock changes must be recorded inside the transaction that applies them.');
        }
    }
}
