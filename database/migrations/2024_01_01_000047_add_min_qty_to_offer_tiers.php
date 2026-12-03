<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P5 Quantity Tiers (approved 2026-12-03): a percentage-off or fixed-amount-off offer on chosen products / categories can
 * discount by quantity - its tiers say "from N items" (offer_tiers.min_qty) instead of an order value. A quantity tier has no
 * minimum order value, so min_order_value may now be empty; the tiers that exist (order-value ones) keep their values.
 * down() refuses while any quantity tier exists - its offers would lose their tiers; restore the database backup instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offer_tiers', function (Blueprint $table) {
            $table->unsignedSmallInteger('min_qty')->nullable()->after('min_order_value'); // a quantity tier: from this many items
        });
        Schema::table('offer_tiers', function (Blueprint $table) {
            $table->decimal('min_order_value', 12, 2)->nullable()->change();               // empty on a quantity tier
        });
    }

    public function down(): void
    {
        if (DB::table('offer_tiers')->whereNotNull('min_qty')->orWhereNull('min_order_value')->exists()) {
            throw new RuntimeException('Cannot roll back: offers have quantity tiers. Restore from the database backup instead.');
        }
        Schema::table('offer_tiers', function (Blueprint $table) {
            $table->decimal('min_order_value', 12, 2)->nullable(false)->change();
        });
        Schema::table('offer_tiers', function (Blueprint $table) {
            $table->dropColumn('min_qty');
        });
    }
};
