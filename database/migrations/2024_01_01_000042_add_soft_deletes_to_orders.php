<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders audit M4 (approved 2026-11-27): orders are soft-deleted (orders.deleted_at). Deleting an order keeps the order
 * and its lines - hidden everywhere in the app - instead of removing them, and its number is never given to another
 * order (Order::generateOrderNumber() counts deleted orders too).
 *
 * Additive for existing rows: every order gets deleted_at = NULL (active), nothing else changes. No index: every query
 * already filters by store first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        // Dropping the column would silently bring every deleted order back as an active one (in lists, reports and
        // customer stats - with its stock already put back and its coupon released).
        if (DB::table('orders')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Cannot roll back: some orders are soft-deleted (orders.deleted_at is set). Restore from the database backup instead.');
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
