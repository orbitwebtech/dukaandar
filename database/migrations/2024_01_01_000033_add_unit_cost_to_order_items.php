<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Historical cost snapshot per order line: the product / variant unit cost at the
 * moment the line was saved, so later cost changes don't rewrite past margins.
 *
 * Nullable on purpose and NOT backfilled: the cost at the time of old sales can't
 * be reconstructed, so old lines stay NULL and reports fall back to the current
 * product / variant cost for them (the previous behaviour).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('unit_cost', 10, 2)->nullable()->after('unit_price');
        });
    }

    public function down(): void
    {
        // Rollback guard: saved cost-at-sale values can't be reconstructed once the column is
        // dropped (reports would silently fall back to today's cost), so refuse while any exist.
        if (Schema::hasColumn('order_items', 'unit_cost')
            && DB::table('order_items')->whereNotNull('unit_cost')->exists()) {
            throw new RuntimeException(
                'Cannot roll back: order items already contain saved cost-at-sale values (order_items.unit_cost). '
                . 'Restore from the database backup instead.'
            );
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
    }
};
