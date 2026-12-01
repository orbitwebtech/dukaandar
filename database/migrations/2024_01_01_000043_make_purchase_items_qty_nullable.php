<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purchases (approved 2026-11-30): an expense line ("Add this to a Product?" unticked) may be saved without a quantity.
 * Its qty is then stored empty (NULL) and the line amount is its cost (PurchaseService::lineTotals()). Product lines
 * always have a quantity - the app requires one.
 *
 * Existing rows are unchanged (all of them have a quantity). Only the column's NULL setting changes: still an unsigned
 * integer, no default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->unsignedInteger('qty')->nullable()->change();
        });
    }

    public function down(): void
    {
        // The column can't become NOT NULL again while lines without a quantity exist, and filling one in would change
        // what those lines say.
        if (DB::table('purchase_items')->whereNull('qty')->exists()) {
            throw new RuntimeException('Cannot roll back: some purchase lines have no quantity (expense lines saved without Qty). Restore from the database backup instead.');
        }

        Schema::table('purchase_items', function (Blueprint $table) {
            $table->unsignedInteger('qty')->nullable(false)->change();
        });
    }
};
