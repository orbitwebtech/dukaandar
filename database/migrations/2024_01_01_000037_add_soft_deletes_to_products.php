<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Safe product deletion: products.deleted_at (Laravel soft deletes).
 *
 * order_items.product_id is ON DELETE CASCADE, so permanently deleting a sold product used to
 * remove its lines from past orders and invoices. Now a product that appears in any order or
 * purchase is archived (deleted_at set) instead: its row, variants and every link stay intact,
 * while it disappears from product lists, pickers, the scanner and stock reports.
 * Products with no history are still permanently deleted (see ProductController::destroy).
 *
 * Additive only: existing rows get deleted_at = NULL, nothing else changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        // Dropping the column would silently bring every archived product back as a live product.
        if (DB::table('products')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Cannot roll back: some products are archived (products.deleted_at is set).');
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
