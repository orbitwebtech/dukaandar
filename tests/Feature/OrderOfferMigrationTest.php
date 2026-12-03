<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderOffer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3, step 1: migration 000045 (order_offers + the offer columns of orders / order_items), its rollback guard,
 * and the OrderOffer / Order / OrderItem model additions (casts, hidden columns, relations, labels).
 */
class OrderOfferMigrationTest extends TestCase
{
    use StockLedgerFixtures;

    private const MIGRATION = 'database/migrations/2024_01_01_000045_add_offers_to_orders.php';
    private const ORDER_COLUMNS = ['offer_discount_amount', 'removed_offer_ids', 'offers_check_pending', 'offers_provisional'];
    private const ITEM_COLUMNS = ['order_offer_id', 'offer_discount_amount', 'offer_units', 'is_reward'];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    /** An order row inserted the way code written before this migration does: none of the new columns. */
    private function legacyOrder(array $over = []): int
    {
        return DB::table('orders')->insertGetId($over + ['store_id' => $this->store->id, 'order_number' => 'ORD-' . str_pad((string) ++$this->n, 4, '0', STR_PAD_LEFT),
            'customer_id' => $this->customer->id, 'order_date' => '2026-12-02', 'subtotal' => 199, 'total' => 199, 'status' => 'confirmed',
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function legacyItem(int $orderId, array $over = []): int
    {
        return DB::table('order_items')->insertGetId($over + ['order_id' => $orderId, 'store_id' => $this->store->id, 'product_id' => $this->shirt->id,
            'qty' => 2, 'unit_price' => 99.5, 'line_total' => 199, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function offerRow(int $orderId, array $over = []): int
    {
        return DB::table('order_offers')->insertGetId($over + ['order_id' => $orderId, 'offer_id' => 12, 'kind' => 'item', 'name' => 'Kurta 20%',
            'type' => 'percent_off', 'terms' => '{"v":1}', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function columns(string $table): array
    {
        return collect(Schema::getColumns($table))->keyBy('name')->all();
    }

    private function assertOfferSchemaGone(): void
    {
        $this->assertFalse(Schema::hasTable('order_offers'));
        foreach (self::ORDER_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('orders', $column), "orders.{$column} dropped");
        }
        foreach (self::ITEM_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('order_items', $column), "order_items.{$column} dropped");
        }
    }

    private function assertOfferSchemaPresent(): void
    {
        $this->assertTrue(Schema::hasTable('order_offers'));
        $this->assertTrue(Schema::hasColumns('orders', self::ORDER_COLUMNS));
        $this->assertTrue(Schema::hasColumns('order_items', self::ITEM_COLUMNS));
    }

    /** The order_items.line_discount_type CHECK (enum) is still enforced - the table was not rebuilt. */
    private function assertLineDiscountTypeCheckKept(int $orderId): void
    {
        try {
            $this->legacyItem($orderId, ['line_discount_type' => 'bogus']);
            $this->fail('the line_discount_type CHECK constraint is gone');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('constraint', $e->getMessage());
        }
    }

    // ================================================================== schema

    public function test_the_new_table_and_columns_exist_with_their_nullability(): void
    {
        $this->assertOfferSchemaPresent();
        $this->assertTrue(Schema::hasColumns('order_offers', ['id', 'order_id', 'offer_id', 'kind', 'position', 'name', 'type', 'terms', 'tier_min',
            'special_price', 'discount_amount', 'created_at', 'updated_at']));

        $offers = $this->columns('order_offers');
        foreach (['order_id', 'offer_id', 'kind', 'position', 'name', 'type', 'terms', 'discount_amount'] as $column) {
            $this->assertFalse($offers[$column]['nullable'], "order_offers.{$column} NOT NULL");
        }
        $this->assertTrue($offers['tier_min']['nullable']);
        $this->assertTrue($offers['special_price']['nullable']);

        $orders = $this->columns('orders');
        $this->assertFalse($orders['offer_discount_amount']['nullable']);
        $this->assertTrue($orders['removed_offer_ids']['nullable']);
        $this->assertFalse($orders['offers_check_pending']['nullable']);
        $this->assertFalse($orders['offers_provisional']['nullable']);

        $items = $this->columns('order_items');
        $this->assertTrue($items['order_offer_id']['nullable']);
        foreach (['offer_discount_amount', 'offer_units', 'is_reward'] as $column) {
            $this->assertFalse($items[$column]['nullable'], "order_items.{$column} NOT NULL");
        }
    }

    public function test_order_offers_has_its_unique_key_its_offer_index_and_only_the_order_foreign_key(): void
    {
        $indexes = collect(Schema::getIndexes('order_offers'));
        $unique = $indexes->first(fn ($i) => $i['unique'] && !$i['primary'] && $i['columns'] === ['order_id', 'offer_id']);
        $this->assertNotNull($unique, 'unique (order_id, offer_id)');
        $this->assertNotNull($indexes->first(fn ($i) => !$i['unique'] && $i['columns'] === ['offer_id']), 'index (offer_id)');

        $foreign = Schema::getForeignKeys('order_offers');
        $this->assertCount(1, $foreign, 'order_id is the only foreign key (no key to offers)');
        $this->assertSame(['order_id'], $foreign[0]['columns']);
        $this->assertSame('orders', $foreign[0]['foreign_table']);
        $this->assertSame('cascade', strtolower($foreign[0]['on_delete']));

        // order_items.order_offer_id: no foreign key, no index
        $this->assertSame([], array_values(array_filter(Schema::getForeignKeys('order_items'), fn ($f) => in_array('order_offer_id', $f['columns'], true))));
        $this->assertSame([], array_values(array_filter(Schema::getIndexes('order_items'), fn ($i) => in_array('order_offer_id', $i['columns'], true))));
    }

    public function test_one_row_per_offer_per_order_and_the_offer_id_needs_no_live_offer(): void
    {
        $order = $this->legacyOrder();
        $other = $this->legacyOrder();
        // offer 12 does not exist (deleted since): the snapshot row is still allowed
        $this->assertSame(0, Offer::count());
        $this->offerRow($order);
        $this->offerRow($other); // the same offer on another order
        $this->offerRow($order, ['offer_id' => 13]);

        try {
            $this->offerRow($order);
            $this->fail('a second row for the same offer on the same order was accepted');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }
        $this->assertSame(3, DB::table('order_offers')->count());

        // the order's rows go with the order (the only foreign key, ON DELETE CASCADE)
        DB::table('orders')->where('id', $order)->delete();
        $this->assertSame([$other], DB::table('order_offers')->pluck('order_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_legacy_partial_inserts_still_work_and_get_the_defaults(): void
    {
        $orderId = $this->legacyOrder();
        $itemId = $this->legacyItem($orderId);
        $offerId = $this->offerRow($orderId);

        $raw = DB::table('orders')->where('id', $orderId)->first();
        $this->assertEquals(0, $raw->offer_discount_amount);
        $this->assertNull($raw->removed_offer_ids);
        $this->assertEquals(0, $raw->offers_check_pending);
        $this->assertEquals(0, $raw->offers_provisional);
        $rawItem = DB::table('order_items')->where('id', $itemId)->first();
        $this->assertNull($rawItem->order_offer_id);
        $this->assertEquals(0, $rawItem->offer_discount_amount);
        $this->assertEquals(0, $rawItem->offer_units);
        $this->assertEquals(0, $rawItem->is_reward);
        $rawOffer = DB::table('order_offers')->where('id', $offerId)->first();
        $this->assertEquals(0, $rawOffer->position);
        $this->assertEquals(0, $rawOffer->discount_amount);
        $this->assertNull($rawOffer->tier_min);
        $this->assertNull($rawOffer->special_price);

        // through the models (casts)
        $order = Order::findOrFail($orderId);
        $this->assertSame('0.00', $order->offer_discount_amount);
        $this->assertNull($order->removed_offer_ids);
        $this->assertFalse($order->offers_check_pending);
        $this->assertFalse($order->offers_provisional);
        $item = OrderItem::findOrFail($itemId);
        $this->assertNull($item->order_offer_id);
        $this->assertSame('0.00', $item->offer_discount_amount);
        $this->assertSame(0, $item->offer_units);
        $this->assertFalse($item->is_reward);
        $this->assertNull($item->orderOffer);
    }

    // ================================================================== rollback guard

    public function test_down_refuses_while_an_order_has_offer_rows(): void
    {
        $orderId = $this->legacyOrder();
        $this->legacyItem($orderId);
        $this->offerRow($orderId);

        try {
            $this->migration()->down();
            $this->fail('down() dropped saved offer data');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('backup', $e->getMessage());
        }
        $this->assertOfferSchemaPresent();
        $this->assertSame(1, DB::table('order_offers')->count());
    }

    public function test_down_refuses_for_each_kind_of_offer_data_on_orders_and_lines(): void
    {
        $orderId = $this->legacyOrder();
        $itemId = $this->legacyItem($orderId);
        $cases = [
            'reward line' => fn () => DB::table('order_items')->where('id', $itemId)->update(['is_reward' => true]),
            'line offer discount' => fn () => DB::table('order_items')->where('id', $itemId)->update(['offer_discount_amount' => 0.01]),
            'order offer discount' => fn () => DB::table('orders')->where('id', $orderId)->update(['offer_discount_amount' => 12.5]),
            'removed offers' => fn () => DB::table('orders')->where('id', $orderId)->update(['removed_offer_ids' => '[5]']),
        ];
        foreach ($cases as $label => $set) {
            $set();
            try {
                $this->migration()->down();
                $this->fail("down() ran with {$label}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('backup', $e->getMessage(), $label);
            }
            $this->assertOfferSchemaPresent();
            // back to no offer data for the next case
            DB::table('orders')->where('id', $orderId)->update(['offer_discount_amount' => 0, 'removed_offer_ids' => null]);
            DB::table('order_items')->where('id', $itemId)->update(['offer_discount_amount' => 0, 'is_reward' => false]);
        }
    }

    public function test_down_drops_cleanly_without_offer_data_and_up_runs_again(): void
    {
        $orderId = $this->legacyOrder(['subtotal' => 249.5, 'total' => 249.5]);
        $itemId = $this->legacyItem($orderId, ['qty' => 1, 'unit_price' => 249.5, 'line_total' => 249.5, 'line_discount_type' => 'flat']);
        $this->assertLineDiscountTypeCheckKept($orderId);

        $this->migration()->down();
        $this->assertOfferSchemaGone();
        // the orders and their lines are untouched
        $this->assertEquals(249.5, DB::table('orders')->where('id', $orderId)->value('total'));
        $this->assertSame('flat', DB::table('order_items')->where('id', $itemId)->value('line_discount_type'));
        $this->assertLineDiscountTypeCheckKept($orderId);

        $this->migration()->up();
        $this->assertOfferSchemaPresent();
        $this->assertSame('0.00', Order::findOrFail($orderId)->offer_discount_amount);
        $this->assertFalse(OrderItem::findOrFail($itemId)->is_reward);
        $this->assertSame(0, DB::table('order_offers')->count());
        $this->assertLineDiscountTypeCheckKept($orderId);
    }

    public function test_the_two_flags_alone_never_block_down(): void
    {
        $orderId = $this->legacyOrder(['status' => 'draft']);
        $this->legacyItem($orderId);
        DB::table('orders')->where('id', $orderId)->update(['offers_check_pending' => true, 'offers_provisional' => true]);

        $this->migration()->down();
        $this->assertOfferSchemaGone();
        $this->assertSame(1, DB::table('orders')->count());

        $this->migration()->up();
        $this->assertOfferSchemaPresent();
        $this->assertFalse(Order::findOrFail($orderId)->offers_provisional, 'the re-added flag starts false');
    }

    // ================================================================== models

    public function test_model_casts_hidden_columns_and_relations(): void
    {
        $order = Order::create(['store_id' => $this->store->id, 'order_number' => 'ORD-0100', 'customer_id' => $this->customer->id, 'order_date' => '2026-12-02',
            'subtotal' => 1000, 'total' => 875.5, 'status' => 'confirmed', 'offer_discount_amount' => 124.5, 'removed_offer_ids' => [7, 3],
            'offers_check_pending' => 1, 'offers_provisional' => 0])->fresh();
        $this->assertSame('124.50', $order->offer_discount_amount);
        $this->assertSame([7, 3], $order->removed_offer_ids);
        $this->assertTrue($order->offers_check_pending);
        $this->assertFalse($order->offers_provisional);

        $terms = ['v' => 1, 'offer' => ['id' => 12, 'name' => 'Diwali'], 'targets' => [], 'get_targets' => [], 'tiers' => []];
        $second = OrderOffer::create(['order_id' => $order->id, 'offer_id' => '15', 'kind' => OrderOffer::KIND_ORDER, 'position' => 1, 'name' => 'Diwali',
            'type' => 'amount_off', 'terms' => $terms, 'tier_min' => 3999, 'discount_amount' => 124.5]);
        $first = OrderOffer::create(['order_id' => $order->id, 'offer_id' => 12, 'kind' => OrderOffer::KIND_REWARD, 'position' => 0, 'name' => 'Free cap',
            'type' => 'order_reward', 'terms' => $terms, 'tier_min' => 4999.5, 'special_price' => 0, 'discount_amount' => 99.5]);

        $row = OrderOffer::findOrFail($second->id);
        $this->assertSame(15, $row->offer_id);
        $this->assertSame(1, $row->position);
        $this->assertSame($terms, $row->terms);
        $this->assertSame('3999.00', $row->tier_min);
        $this->assertNull($row->special_price);
        $this->assertSame('124.50', $row->discount_amount);
        $this->assertSame('0.00', OrderOffer::findOrFail($first->id)->special_price);

        $array = $row->toArray();
        foreach (['terms', 'tier_min', 'special_price'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $array, "{$hidden} never goes out");
        }
        $this->assertSame(['offer_id' => 15, 'kind' => 'order', 'position' => 1, 'name' => 'Diwali', 'type' => 'amount_off', 'discount_amount' => '124.50'],
            array_intersect_key($array, array_flip(['offer_id', 'kind', 'position', 'name', 'type', 'discount_amount'])));
        $this->assertStringNotContainsString('terms', json_encode($order->load('orderOffers')->toArray()));

        // orderOffers: by position, then id
        $this->assertSame([$first->id, $second->id], $order->orderOffers->pluck('id')->all());
        // order(): includes a soft-deleted order
        $order->delete();
        $this->assertSame($order->id, $row->fresh()->order->id);

        $item = OrderItem::create(['order_id' => $order->id, 'store_id' => $this->store->id, 'product_id' => $this->cap->id, 'qty' => 1, 'unit_price' => 99.5,
            'line_total' => 0, 'order_offer_id' => $first->id, 'offer_discount_amount' => 99.5, 'offer_units' => '1', 'is_reward' => 1])->fresh();
        $this->assertSame('99.50', $item->offer_discount_amount);
        $this->assertSame(1, $item->offer_units);
        $this->assertTrue($item->is_reward);
        $this->assertSame($first->id, $item->orderOffer->id);
    }

    public function test_line_and_totals_labels(): void
    {
        $orderId = $this->legacyOrder();
        $row = fn (array $attrs) => new OrderOffer($attrs + ['order_id' => $orderId, 'offer_id' => 1, 'position' => 0, 'terms' => []]);
        $item = fn (array $attrs) => new OrderItem($attrs + ['qty' => 1, 'unit_price' => 399, 'offer_discount_amount' => 0, 'offer_units' => 0, 'is_reward' => false]);

        $free = $row(['kind' => 'reward', 'name' => 'Free cap', 'type' => 'order_reward', 'special_price' => 0]);
        $this->assertSame('Free cap: 1 free', $free->lineLabel($item(['is_reward' => true, 'offer_units' => 1, 'offer_discount_amount' => 399])));
        $this->assertSame('Free cap: 2 free', $free->lineLabel($item(['is_reward' => true, 'qty' => 3, 'offer_units' => 2, 'offer_discount_amount' => 798])));
        $at99 = $row(['kind' => 'reward', 'name' => 'Kurta deal', 'type' => 'order_reward', 'special_price' => 99]);
        $this->assertSame('Kurta deal: 1 at ₹99', $at99->lineLabel($item(['is_reward' => true, 'offer_units' => 1, 'offer_discount_amount' => 300])));
        $atPaise = $row(['kind' => 'reward', 'name' => 'Lehenga deal', 'type' => 'order_reward', 'special_price' => 1299.5]);
        $this->assertSame('Lehenga deal: 2 at ₹1,299.50', $atPaise->lineLabel($item(['is_reward' => true, 'qty' => 2, 'unit_price' => 2499,
            'offer_units' => 2, 'offer_discount_amount' => 2399])));
        // a reward line that got no units: the name only
        $this->assertSame('Free cap', $free->lineLabel($item(['is_reward' => true, 'offer_units' => 0])));

        $b2g1 = $row(['kind' => 'item', 'name' => 'Buy 2 Get 1', 'type' => 'buy_x_get_y']);
        // 1 unit × 399 = 399.00 off: free
        $this->assertSame('Buy 2 Get 1: 1 free', $b2g1->lineLabel($item(['qty' => 3, 'offer_units' => 1, 'offer_discount_amount' => 399])));
        // 3 × 33.30 = 99.90 off exactly (float noise must not matter): free
        $this->assertSame('Buy 2 Get 1: 3 free', $b2g1->lineLabel($item(['qty' => 6, 'unit_price' => 33.3, 'offer_units' => 3, 'offer_discount_amount' => 99.9])));
        // 1 unit at 50 % off: 199.50 of 399.00 - discounted
        $this->assertSame('Buy 2 Get 1: 1 discounted', $b2g1->lineLabel($item(['qty' => 2, 'offer_units' => 1, 'offer_discount_amount' => 199.5])));
        // a bought (paid) line of the offer: no units, the name only
        $this->assertSame('Buy 2 Get 1', $b2g1->lineLabel($item(['qty' => 2, 'offer_units' => 0])));

        $pct = $row(['kind' => 'item', 'name' => 'Kurta 20%', 'type' => 'percent_off']);
        $this->assertSame('Kurta 20%', $pct->lineLabel($item(['offer_discount_amount' => 79.8])));

        $this->assertSame('Offer: Diwali ₹500 off', $row(['kind' => 'order', 'name' => 'Diwali ₹500 off', 'type' => 'amount_off'])->totalsLabel());
    }
}
