<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Offers Phase 3: offers applied to orders.
 *  - order_offers: one row per offer applied to an order - a snapshot of the offer as it was applied (name, type, its
 *    terms as JSON, the tier reached, the special price of a reward) and what it took off. Kept when the offer is edited
 *    or deleted later, so the order keeps its saved terms and the store can count the offer's uses.
 *  - orders: offer_discount_amount (the order-discount offer's amount, separate from the coupon / manual discount_amount),
 *    removed_offer_ids (offers the staff removed from this order; NULL when none), offers_check_pending (a duplicated draft:
 *    its first save checks the offers again) and offers_provisional (offers applied while the order was a Draft or
 *    Cancelled: confirming it checks that they are still running).
 *  - order_items: order_offer_id (the order_offers row that discounted the line), offer_discount_amount (the line's item-offer
 *    or special-price discount), offer_units (units discounted: Buy X Get Y's discounted units, a reward's units) and
 *    is_reward (the line was added as an offer's reward).
 * Additive for existing rows: every order and line gets the defaults (no offers), nothing else changes.
 *
 * Foreign keys: order_offers.order_id -> orders ON DELETE CASCADE is the only one.
 *  - order_offers.offer_id has NO foreign key on purpose. OfferService::save() locks the offer row and then takes shared
 *    locks on products / variants through the offer_tiers / offer_items foreign keys, while an order save already holds
 *    exclusive locks on its product rows; a key from order data to offers would make the order save S-lock the offer row
 *    too - the two in opposite order, a new deadlock path. It also keeps the row (and its snapshot) when the offer is deleted.
 *  - order_items.order_offer_id has no foreign key and no index: adding one would make SQLite rebuild order_items (losing
 *    the line_discount_type CHECK in the test schema) and MySQL copy the whole table. The app writes it with the line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete(); // the ONLY foreign key (see above)
            $table->unsignedBigInteger('offer_id');                          // the original offer's id; no foreign key
            $table->string('kind', 10);                                      // item | order | reward
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('name');
            $table->string('type', 20);                                      // percent_off | amount_off | buy_x_get_y | order_reward
            $table->json('terms');                                           // the offer's terms when applied (version 1)
            $table->decimal('tier_min', 12, 2)->nullable();                  // the tier reached (tiered offers)
            $table->decimal('special_price', 10, 2)->nullable();             // reward rows: the special price, 0 = free
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['order_id', 'offer_id']);
            $table->index('offer_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('offer_discount_amount', 12, 2)->default(0);
            $table->json('removed_offer_ids')->nullable();                   // NULL when empty
            $table->boolean('offers_check_pending')->default(false);
            $table->boolean('offers_provisional')->default(false);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('order_offer_id')->nullable();        // no foreign key, no index (see above)
            $table->decimal('offer_discount_amount', 12, 2)->default(0);
            $table->unsignedInteger('offer_units')->default(0);
            $table->boolean('is_reward')->default(false);
        });
    }

    public function down(): void
    {
        // Dropping these would silently lose the offers saved on orders: the orders' totals would no longer add up (their
        // offer discounts gone), reward lines would look like normal lines at a wrong price, and removed offers would come
        // back. The two flags alone never block: they hold no money.
        $offerData = (Schema::hasTable('order_offers') && DB::table('order_offers')->exists())
            || (Schema::hasColumn('order_items', 'is_reward') && DB::table('order_items')->where('is_reward', true)->exists())
            || (Schema::hasColumn('order_items', 'offer_discount_amount') && DB::table('order_items')->where('offer_discount_amount', '!=', 0)->exists())
            || (Schema::hasColumn('orders', 'offer_discount_amount') && DB::table('orders')->where('offer_discount_amount', '!=', 0)->exists())
            || (Schema::hasColumn('orders', 'removed_offer_ids') && DB::table('orders')->whereNotNull('removed_offer_ids')->exists());
        if ($offerData) {
            throw new RuntimeException('Cannot roll back: orders contain offer data (order_offers rows, reward lines, offer discounts or removed offers). Restore from the database backup instead.');
        }

        $itemColumns = array_values(array_filter(['order_offer_id', 'offer_discount_amount', 'offer_units', 'is_reward'],
            fn ($column) => Schema::hasColumn('order_items', $column)));
        if ($itemColumns) {
            Schema::table('order_items', function (Blueprint $table) use ($itemColumns) {
                $table->dropColumn($itemColumns);
            });
        }
        $orderColumns = array_values(array_filter(['offer_discount_amount', 'removed_offer_ids', 'offers_check_pending', 'offers_provisional'],
            fn ($column) => Schema::hasColumn('orders', $column)));
        if ($orderColumns) {
            Schema::table('orders', function (Blueprint $table) use ($orderColumns) {
                $table->dropColumn($orderColumns);
            });
        }
        Schema::dropIfExists('order_offers');
    }
};
