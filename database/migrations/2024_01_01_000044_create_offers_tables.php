<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offers Phase 1: promotional offers, one store each (like coupons and products).
 *  - offers: the offer and its settings. The type columns are strings, not ENUMs, so later phases can add types without a
 *    MySQL-only ALTER ... MODIFY (the SQLite test schema can't run those; see tests/Concerns/BuildsIsolatedSqliteSchema).
 *  - offer_tiers: order-value tiers - a fixed amount off the order, or a reward item at a special price (0 = free).
 *  - offer_items: the products / categories an offer covers (role "target"; for Buy X Get Y the items to buy) and, for
 *    Buy X Get Y, the items given at a discount (role "get").
 * Products, variants and categories keep being deleted the way they are today: a deleted product or category leaves the
 * offers it was in (cascade); a tier whose reward item is deleted stays, without it, and the offer list flags it.
 * Schedule columns are DATETIME (stored as entered, no time-zone conversion, no 2038 limit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('description', 500)->nullable();
            $table->string('type', 20);                                   // percent_off | amount_off | buy_x_get_y | order_reward
            $table->string('applies_to', 20)->default('order');           // order | products | categories (Buy X Get Y: the items to buy)
            $table->decimal('discount_value', 10, 2)->nullable();          // percent_off: the %; amount_off on items: ₹ off each unit
            $table->decimal('max_discount', 12, 2)->nullable();            // percent_off: the most it takes off (optional)
            $table->decimal('min_order_value', 12, 2)->nullable();         // optional minimum (tiered offers keep theirs on the tiers)
            $table->unsignedInteger('buy_qty')->nullable();                // Buy X Get Y
            $table->unsignedInteger('get_qty')->nullable();
            $table->string('get_applies_to', 20)->nullable();              // same | products | categories
            $table->decimal('get_discount_percent', 5, 2)->nullable();     // 100 = free
            $table->unsignedInteger('max_uses_per_order')->nullable();     // how many times it repeats in one order (optional)
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('priority')->default(0);
            $table->timestamps();

            $table->index(['store_id', 'active']);
        });

        Schema::create('offer_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);          // lowest minimum first
            $table->decimal('min_order_value', 12, 2);
            $table->decimal('discount_value', 12, 2)->nullable();          // amount_off: ₹ off the order
            $table->foreignId('reward_product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('reward_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->decimal('reward_price', 10, 2)->nullable();            // order_reward: the special price, 0 = free
            $table->unsignedInteger('reward_qty')->nullable();
            $table->timestamps();
        });

        Schema::create('offer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->string('role', 10);                                    // target | get
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->index(['offer_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offer_items');
        Schema::dropIfExists('offer_tiers');
        Schema::dropIfExists('offers');
    }
};
