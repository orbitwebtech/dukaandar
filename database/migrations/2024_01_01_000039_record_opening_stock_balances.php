<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Opening balances (approved decisions D1 / C5): when the stock history starts, every stock row that already holds
 * stock gets ONE `opening_balance` row with its current stock, so from then on
 *     stock_qty = sum(quantity_change) = balance_after of the row's latest movement.
 *
 *  - simple products: active, draft AND archived (deleted_at is deliberately ignored) with stock_qty <> 0;
 *  - variants: of every product, archived products included, with stock_qty <> 0;
 *  - variable products themselves never get a row (their parent stock_qty is not used);
 *  - zero stock gets no row (only non-zero changes are recorded); negative stock is included.
 *
 * Idempotent: a stock row that already has any movement is skipped, so running it again adds nothing.
 * Uses the query builder only (no app models), inside one transaction.
 */
return new class extends Migration
{
    private const TYPE = 'opening_balance';
    private const NOTE = 'Stock on hand when stock history started';

    public function up(): void
    {
        DB::transaction(function () {
            $now = now();

            DB::table('products')
                ->select('products.id', 'products.store_id', 'products.stock_qty')
                ->where('products.type', 'simple')
                ->where('products.stock_qty', '<>', 0)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('stock_movements')
                    ->whereColumn('stock_movements.product_id', 'products.id')
                    ->whereNull('stock_movements.variant_id'))
                ->chunkById(500, function ($products) use ($now) {
                    DB::table('stock_movements')->insert($products->map(fn ($p) => $this->row(
                        (int) $p->store_id, (int) $p->id, null, null, (int) $p->stock_qty, $now
                    ))->all());
                }, 'products.id', 'id');

            DB::table('product_variants')
                ->select('product_variants.id', 'product_variants.store_id', 'product_variants.product_id', 'product_variants.attributes', 'product_variants.stock_qty')
                ->where('product_variants.stock_qty', '<>', 0)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('stock_movements')
                    ->whereColumn('stock_movements.variant_id', 'product_variants.id'))
                ->chunkById(500, function ($variants) use ($now) {
                    DB::table('stock_movements')->insert($variants->map(fn ($v) => $this->row(
                        (int) $v->store_id, (int) $v->product_id, (int) $v->id, $this->label($v->attributes), (int) $v->stock_qty, $now
                    ))->all());
                }, 'product_variants.id', 'id');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('stock_movements')) {
            return;
        }
        // Once real movements exist, removing the opening balances would break the history (sum of changes = stock).
        if (DB::table('stock_movements')->where('type', '<>', self::TYPE)->exists()) {
            throw new RuntimeException('Cannot roll back: stock movements other than opening balances already exist. Restore from the database backup instead.');
        }

        DB::table('stock_movements')->where('type', self::TYPE)->delete();
    }

    private function row(int $storeId, int $productId, ?int $variantId, ?string $label, int $stock, $now): array
    {
        return [
            'store_id' => $storeId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'variant_label' => $label,
            'type' => self::TYPE,
            'quantity_change' => $stock,
            'balance_after' => $stock,
            'reason' => null,
            'note' => self::NOTE,
            'order_id' => null,
            'purchase_id' => null,
            'reference_label' => null,
            'user_id' => null,
            'user_name' => null,
            'created_at' => $now,
        ];
    }

    /** "Color: Red, Size: M" - the same text ProductVariant::getAttributeLabel() builds from the attributes JSON. */
    private function label(mixed $attributes): ?string
    {
        $attrs = is_string($attributes) ? json_decode($attributes, true) : $attributes;
        if (empty($attrs) || !is_array($attrs)) {
            return null;
        }

        return collect($attrs)
            ->map(fn ($v, $k) => "$k: " . (is_array($v) || is_object($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v))
            ->implode(', ');
    }
};
