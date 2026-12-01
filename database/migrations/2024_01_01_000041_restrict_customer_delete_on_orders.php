<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orders audit C2: orders.customer_id ON DELETE CASCADE -> RESTRICT.
 *
 * The app now soft-deletes customers (000040), so it never removes a customer row. RESTRICT is the safety net for
 * everything else (tinker, a future code path, manual SQL): the database itself refuses to hard-delete a customer
 * who still has orders, instead of silently deleting those orders, their lines and their invoices.
 * Only the delete rule changes; the foreign key keeps its name and its existing customer_id index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
            $table->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
            $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
        });
    }
};
