<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Line items of a purchase bill.
 *
 * item_type:
 *   expense      - normal purchase line, no product, no stock change
 *   new_simple   - created a new simple product (product_id set)
 *   new_variable - created a variant of a new variable product (product_id + variant_id set)
 *   existing_simple   - added stock to a simple product that already existed (product_id set)
 *   existing_variable - added stock to one variant of an existing variable product
 *                       (product_id + variant_id set; one line per purchased variant)
 *
 * Price-history (audit) columns, used by the existing_* lines, record what the line did to the
 * product's / variant's prices, so the history is visible on the bill (and a future reversal has
 * the old values). For existing_variable, "selling price" means the variant's price.
 *   previous_cost_price     cost_price just before this purchase
 *   cost_price_updated      whether this purchase set cost_price to its cost
 *   previous_selling_price  selling price just before this purchase
 *   new_selling_price       selling price this purchase set (NULL = unchanged)
 *
 * (Consolidated: this file also contains what were migrations 000034 and 000035; the final
 * schema is identical to running the three separately.)
 *
 * Every existing purchase is backfilled as ONE expense item, so old bills and
 * report totals stay exactly the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('group_no')->default(1);   // card number on the bill
            $table->unsignedSmallInteger('sort_order')->default(1); // row order inside the card
            $table->enum('item_type', ['expense', 'new_simple', 'new_variable', 'existing_simple', 'existing_variable'])->default('expense');
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('item_name');                 // snapshot
            $table->string('variant_label')->nullable(); // snapshot, e.g. "Color: Red, Size: S"
            $table->unsignedInteger('qty');
            $table->decimal('cost', 12, 2);              // per unit, before GST
            $table->decimal('gst_percent', 5, 2)->default(0);
            $table->decimal('subtotal', 12, 2);          // qty * cost
            $table->decimal('gst_amount', 12, 2)->default(0);
            $table->decimal('total', 12, 2);             // subtotal + gst_amount
            $table->integer('stock_applied')->default(0); // stock this line has added
            $table->decimal('previous_cost_price', 10, 2)->nullable();
            $table->boolean('cost_price_updated')->default(false);
            $table->decimal('previous_selling_price', 10, 2)->nullable();
            $table->decimal('new_selling_price', 10, 2)->nullable();
            $table->timestamps();

            $table->index(['store_id', 'product_id']);
        });

        DB::transaction(function () {
            DB::table('purchases')
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))
                      ->from('purchase_items')
                      ->whereColumn('purchase_items.purchase_id', 'purchases.id');
                })
                ->orderBy('id')
                ->chunkById(500, function ($purchases) {
                    $rows = [];
                    foreach ($purchases as $p) {
                        $rows[] = [
                            'purchase_id' => $p->id,
                            'store_id' => $p->store_id,
                            'group_no' => 1,
                            'sort_order' => 1,
                            'item_type' => 'expense',
                            'product_id' => null,
                            'variant_id' => null,
                            'item_name' => $p->product_name ?? 'Purchase',
                            'variant_label' => null,
                            'qty' => (int) $p->qty,
                            'cost' => $p->cost,
                            'gst_percent' => $p->gst_percent ?? 0,
                            'subtotal' => round((float) $p->total - (float) $p->gst_amount, 2),
                            'gst_amount' => $p->gst_amount,
                            'total' => $p->total,
                            'stock_applied' => 0,
                            'created_at' => $p->created_at,
                            'updated_at' => $p->updated_at,
                        ];
                    }
                    DB::table('purchase_items')->insert($rows);
                });
        });
    }

    public function down(): void
    {
        // Rollback guards carried over from the former migrations 000035 and 000034 (checked in
        // the order a rollback used to reach them): refuse while lines exist that changed the
        // stock / prices of existing products, since dropping them would lose that history.
        if (Schema::hasTable('purchase_items')) {
            if (DB::table('purchase_items')->where('item_type', 'existing_variable')->exists()) {
                throw new RuntimeException('Cannot roll back: purchases already contain existing-variant lines.');
            }
            if (DB::table('purchase_items')->where('item_type', 'existing_simple')->exists()) {
                throw new RuntimeException('Cannot roll back: purchases already contain existing-product lines.');
            }
        }

        Schema::dropIfExists('purchase_items');
    }
};
