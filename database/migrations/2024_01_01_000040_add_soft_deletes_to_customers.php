<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders audit C2: customers are soft-deleted (customers.deleted_at), so deleting a customer never removes their
 * orders, order lines, coupon issuances or invoices (orders.customer_id was ON DELETE CASCADE - see 000041).
 *
 * The WhatsApp number stays unique per store among ACTIVE customers only, so a deleted customer's number can be
 * used again for a new customer while the deleted record (and its history) stays intact:
 *  - MySQL 8.0.13+: a functional unique index on (store_id, whatsapp, CASE WHEN deleted_at IS NULL THEN 1 END);
 *  - MariaDB (no functional and no partial indexes): a STORED generated column customers.active_flag holding the same
 *    CASE value (1 = active, NULL = deleted) and a plain unique index on (store_id, whatsapp, active_flag);
 *  - SQLite (the test database): a partial unique index on (store_id, whatsapp) WHERE deleted_at IS NULL.
 * Deleted rows give NULL, and NULLs never collide in a unique index. The new index is created BEFORE the old
 * (store_id, whatsapp) one is dropped, so uniqueness is never missing.
 *
 * Every step checks first, so the migration also completes a run that stopped half-way - the first version of this
 * file added deleted_at on MariaDB and then failed on the MySQL-only index - and changes nothing already in place.
 * Additive for existing rows: no row is updated or deleted (existing customers keep their deleted_at).
 */
return new class extends Migration
{
    private const ACTIVE_UNIQUE = 'customers_store_id_whatsapp_active_unique';
    private const OLD_UNIQUE = 'customers_store_id_whatsapp_unique';
    private const ACTIVE_FLAG = 'active_flag'; // MariaDB only

    public function up(): void
    {
        if (!Schema::hasColumn('customers', 'deleted_at')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->softDeletes();
            });
        }

        if (!Schema::hasIndex('customers', self::ACTIVE_UNIQUE)) {
            if ($this->onMariaDb()) {
                if (!Schema::hasColumn('customers', self::ACTIVE_FLAG)) {
                    DB::statement('ALTER TABLE customers ADD COLUMN ' . self::ACTIVE_FLAG
                        . ' TINYINT UNSIGNED AS (CASE WHEN deleted_at IS NULL THEN 1 END) STORED'
                        . " COMMENT '1 = active customer, NULL = deleted (for " . self::ACTIVE_UNIQUE . ")'");
                }
                DB::statement('CREATE UNIQUE INDEX ' . self::ACTIVE_UNIQUE
                    . ' ON customers (store_id, whatsapp, ' . self::ACTIVE_FLAG . ')');
            } elseif (Schema::getConnection() instanceof MySqlConnection) {
                DB::statement('CREATE UNIQUE INDEX ' . self::ACTIVE_UNIQUE
                    . ' ON customers (store_id, whatsapp, ((CASE WHEN deleted_at IS NULL THEN 1 END)))');
            } else {
                DB::statement('CREATE UNIQUE INDEX ' . self::ACTIVE_UNIQUE
                    . ' ON customers (store_id, whatsapp) WHERE deleted_at IS NULL');
            }
        }

        if (Schema::hasIndex('customers', self::OLD_UNIQUE)) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropUnique(['store_id', 'whatsapp']);
            });
        }
    }

    public function down(): void
    {
        // Dropping the column would silently bring every deleted customer back as an active one (and their numbers
        // could then collide with the customers who reused them).
        if (Schema::hasColumn('customers', 'deleted_at') && DB::table('customers')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Cannot roll back: some customers are soft-deleted (customers.deleted_at is set). Restore from the database backup instead.');
        }

        // The old index first, then drop the new one: uniqueness is never missing
        if (!Schema::hasIndex('customers', self::OLD_UNIQUE)) {
            Schema::table('customers', function (Blueprint $table) {
                $table->unique(['store_id', 'whatsapp']);
            });
        }
        if (Schema::hasIndex('customers', self::ACTIVE_UNIQUE)) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropIndex(self::ACTIVE_UNIQUE);
            });
        }
        if (Schema::hasColumn('customers', self::ACTIVE_FLAG)) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn(self::ACTIVE_FLAG);
            });
        }
        if (Schema::hasColumn('customers', 'deleted_at')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropSoftDeletes();
            });
        }
    }

    /** MariaDB has no functional and no partial indexes - whichever driver (mysql or mariadb) connects to it. */
    private function onMariaDb(): bool
    {
        $connection = Schema::getConnection();

        return $connection instanceof MySqlConnection
            && ($connection->isMaria() || str_contains((string) $connection->scalar('select version()'), 'MariaDB'));
    }
};
