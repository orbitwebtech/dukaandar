<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock movement history (ledger): one row per actual, non-zero change of a stock row (a simple product's
 * stock_qty or a variant's stock_qty), written by App\Services\StockService inside the same transaction as the
 * change itself. Rows are a permanent record: the app only ever inserts them.
 *
 * Foreign keys (approved design C8):
 *  - product_id  -> products            ON DELETE CASCADE   (a permanently deleted product takes its rows along, D9)
 *  - variant_id  -> product_variants    ON DELETE SET NULL  (variant_label keeps the name)
 *  - order_id    -> orders              ON DELETE SET NULL  (reference_label keeps the order number)
 *  - purchase_id -> purchases           ON DELETE SET NULL  (reference_label keeps "Purchase #N")
 *  - store_id and user_id have NO foreign key on purpose. InnoDB takes a shared lock on the referenced row for every
 *    foreign-key check. Every stock flow already holds the product / variant / order / purchase row it references,
 *    so those checks never wait; a store_id or user_id key would make flows that never lock the store row (Adjust
 *    Stock, order edit, quick status change, purchase line edit ...) lock it at the END of their transaction, after
 *    the product rows - the reverse of the store -> products order the other flows use (a new deadlock path).
 *    store_id is always copied from the product row; user_name is kept as a snapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');                  // no foreign key (see above)
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->string('variant_label')->nullable();            // snapshot, e.g. "Color: Red, Size: M"
            $table->string('type', 30);                              // see StockService type constants
            $table->integer('quantity_change');                      // signed, never 0
            $table->integer('balance_after');                        // the stock row's value after this change
            $table->string('reason', 50)->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('purchase_id')->nullable();
            $table->string('reference_label', 100)->nullable();     // snapshot: "ORD-0049", "Purchase #38", "CSV import"
            $table->unsignedBigInteger('user_id')->nullable();       // no foreign key (see above)
            $table->string('user_name')->nullable();                 // snapshot of who made the change
            $table->timestamp('created_at')->useCurrent();

            // History of one product in order; also the index the product_id foreign key uses.
            $table->index(['product_id', 'id']);

            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('variant_id')->references('id')->on('product_variants')->nullOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $table->foreign('purchase_id')->references('id')->on('purchases')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Dropping the table would silently lose the stock history.
        if (Schema::hasTable('stock_movements') && DB::table('stock_movements')->exists()) {
            throw new RuntimeException('Cannot roll back: stock_movements contains stock history. Restore from the database backup instead.');
        }

        Schema::dropIfExists('stock_movements');
    }
};
