<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns `purchases` into a bill header for multi-item purchases.
 * Line items live in `purchase_items` (next migration).
 *
 * - Adds `subtotal` (bill total before GST) and backfills it as total - gst_amount.
 * - Makes the legacy single-item columns nullable. They are no longer written by
 *   new code but are intentionally kept (cleanup deferred to a later release).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->decimal('subtotal', 12, 2)->default(0)->after('gst_percent');
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->string('product_name')->nullable()->change();
            $table->integer('qty')->nullable()->change();
            $table->decimal('cost', 12, 2)->nullable()->change();
            $table->decimal('gst_percent', 5, 2)->nullable()->default(0)->change();
        });

        // Single UPDATE statement, so it is atomic on its own.
        DB::table('purchases')->update(['subtotal' => DB::raw('total - gst_amount')]);
    }

    public function down(): void
    {
        // Multi-item purchases (created after this migration) have no legacy
        // single-item values, so they cannot be squeezed back into these columns.
        $hasNewStyleRows = DB::table('purchases')
            ->where(function ($q) {
                $q->whereNull('product_name')
                  ->orWhereNull('qty')
                  ->orWhereNull('cost')
                  ->orWhereNull('gst_percent');
            })
            ->exists();

        if ($hasNewStyleRows) {
            throw new RuntimeException(
                'Cannot roll back: purchases without legacy single-item values exist. '
                . 'Restore from the database backup instead.'
            );
        }

        Schema::table('purchases', function (Blueprint $table) {
            $table->string('product_name')->nullable(false)->change();
            $table->integer('qty')->nullable(false)->change();
            $table->decimal('cost', 12, 2)->nullable(false)->change();
            $table->decimal('gst_percent', 5, 2)->nullable(false)->default(0)->change();
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('subtotal');
        });
    }
};
