<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders audit C2: customers are soft-deleted (customers.deleted_at), so deleting a customer never removes their
 * orders, order lines, coupon issuances or invoices (orders.customer_id was ON DELETE CASCADE - see 000041).
 *
 * The WhatsApp number stays unique per store among ACTIVE customers only, so a deleted customer's number can be
 * used again for a new customer while the deleted record (and its history) stays intact:
 *  - MySQL: a functional unique index on (store_id, whatsapp, CASE WHEN deleted_at IS NULL THEN 1 END) - deleted
 *    rows give NULL, and NULLs never collide in a unique index;
 *  - SQLite (the test database): a partial unique index on (store_id, whatsapp) WHERE deleted_at IS NULL.
 * The new index is created BEFORE the old (store_id, whatsapp) one is dropped, so uniqueness is never missing.
 *
 * Additive for existing rows: every customer gets deleted_at = NULL (active), nothing else changes.
 */
return new class extends Migration
{
    private const ACTIVE_UNIQUE = 'customers_store_id_whatsapp_active_unique';

    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->softDeletes();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('CREATE UNIQUE INDEX ' . self::ACTIVE_UNIQUE
                . ' ON customers (store_id, whatsapp, ((CASE WHEN deleted_at IS NULL THEN 1 END)))');
        } else {
            DB::statement('CREATE UNIQUE INDEX ' . self::ACTIVE_UNIQUE
                . ' ON customers (store_id, whatsapp) WHERE deleted_at IS NULL');
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['store_id', 'whatsapp']);
        });
    }

    public function down(): void
    {
        // Dropping the column would silently bring every deleted customer back as an active one (and their numbers
        // could then collide with the customers who reused them).
        if (DB::table('customers')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Cannot roll back: some customers are soft-deleted (customers.deleted_at is set). Restore from the database backup instead.');
        }

        // The old index first, then drop the new one: uniqueness is never missing
        Schema::table('customers', function (Blueprint $table) {
            $table->unique(['store_id', 'whatsapp']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(self::ACTIVE_UNIQUE);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
