<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store Lock A2 (approved 2026-12-03): each store's dedicated lock rows.
 *
 * Until now the store row itself was the lock of order numbers (order create / duplicate), SKUs (product create / edit /
 * copy / import) and purchases that create products. Every insert of a row that belongs to the store (an order line, a
 * customer, an offer...) also takes a shared lock on the store row - its foreign key check - so a flow holding product
 * locks and inserting such a row waited behind one holding the store row and waiting for those products: the order
 * edit / create deadlock (and the offer switch waiting behind a create). The flows now lock a row of this table instead:
 *  - 'order_numbers': order create and duplicate (the number is read under it; Order::generateOrderNumber is unchanged);
 *  - 'catalog': SKU changes and purchases that create products.
 * App\Support\StoreLock takes them; a store gets its rows when it is created (Store created event) and the stores that
 * exist get them here. The table holds no business data: down() just drops it.
 */
return new class extends Migration
{
    private const NAMES = ['order_numbers', 'catalog'];

    public function up(): void
    {
        Schema::create('store_locks', function (Blueprint $table) {
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 32);
            $table->primary(['store_id', 'name']);
        });

        DB::table('stores')->orderBy('id')->pluck('id')->chunk(500)->each(function ($ids) {
            $rows = [];
            foreach ($ids as $id) {
                foreach (self::NAMES as $name) {
                    $rows[] = ['store_id' => $id, 'name' => $name];
                }
            }
            DB::table('store_locks')->insertOrIgnore($rows);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_locks');
    }
};
