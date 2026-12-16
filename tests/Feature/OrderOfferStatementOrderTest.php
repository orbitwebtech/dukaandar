<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Order;
use App\Models\OrderOffer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\OrderOfferPricing;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3 (contract §0 rule 6): an order saved with offers keeps the statement windows of the order transactions
 * (Issue #5, M6, the ledger), in the way StockLockOrderTest / OrderStockReservationTest / StockLedgerOrderSourcesTest read
 * them:
 *  - ONE transaction (no nested one: a savepoint would fire a second BEGIN);
 *  - before the products lock only the transaction's first lock(s): the store row (create), the order row and its lines (edit);
 *  - every offer read (offers, offer_tiers, offer_items, order_offers) after the reservations read (M6) - so after the stock-row
 *    locks, and on MySQL inside the snapshot those locks start;
 *  - the order_offers writes before the first stock_movements insert, and the ledger inserts LAST;
 *  - no locking read of an offer table. SQLite compiles no lock clause, so the query grammar records the tables each query
 *    asked to lock; the source of the offer code is checked too.
 * Two scenarios, each for a create and an edit (delivered, so the ledger is written): a coupon with an item offer and a reward,
 * and an order-discount offer with an item offer and a reward.
 */
class OrderOfferStatementOrderTest extends TestCase
{
    use StockLedgerFixtures;

    private const STORE_LOCK = '/^select \* from "store_locks" where "store_id" = \? and "name" = \?/'; // Store Lock A2: the order-number lock row
    private const ORDER_LOCK = '/^select \* from "orders" where "store_id" = \? and "orders"\."id" = \?/';
    private const LINES_LOCK = '/^select \* from "order_items" where "order_items"\."order_id" = \?/';
    private const PRODUCTS_LOCK = '/^select \* from "products" where "store_id" = \? and "id" in /';
    private const VARIANTS_LOCK = '/^select \* from "product_variants" where "store_id" = \? and "id" in /';
    private const RESERVATIONS = '/from "order_items" inner join "orders" on .*"orders"\."status" = \?/';
    private const OFFER_READ = '/^select .* from "(offers|offer_tiers|offer_items|order_offers)"/';
    private const OFFER_WRITE = '/^(insert into|update|delete from) "order_offers"/';
    private const LEDGER = '/^insert into "stock_movements"/';
    private const OFFER_TABLES = ['offers', 'offer_tiers', 'offer_items', 'order_offers'];

    private Category $kurtaCat;
    private Product $kurtaA;
    private Product $sareeOne;
    private Product $beltP;
    private Product $lehenga;
    private ProductVariant $lehRed;

    protected function setUp(): void
    {
        parent::setUp();
        // WhatsApp off whatever the developer's .env holds: with real META_* keys the automatic sending (AutoSend, after
        // the commit) reads the store's settings - an extra statement these windows do not expect
        config(['services.meta.app_id' => null, 'services.meta.app_secret' => null, 'services.meta.config_id' => null]);
        $this->setUpLedgerFixtures();
        $this->kurtaCat = Category::create(['store_id' => $this->store->id, 'name' => 'Kurta']);
        $this->kurtaA = $this->product(['name' => 'Kurta A', 'sku' => 'KURTAA', 'selling_price' => 599, 'category_id' => $this->kurtaCat->id, 'stock_qty' => 100]);
        $this->sareeOne = $this->product(['name' => 'Saree One', 'sku' => 'SAREEONE', 'selling_price' => 1999, 'stock_qty' => 100]);
        $this->beltP = $this->product(['name' => 'Belt', 'sku' => 'BELT', 'selling_price' => 99.50, 'stock_qty' => 100]);
        $this->lehenga = $this->product(['name' => 'Lehenga', 'sku' => 'LEHENGA', 'type' => 'variable', 'selling_price' => null]);
        $this->lehRed = $this->variant($this->lehenga, 'LEH-RED', ['Color' => 'Red'], 100);
        $this->lehRed->update(['price' => 2499]);
    }

    // ------------------------------------------------------------------ helpers

    private function offer(array $attrs, array $targets = [], array $tiers = []): Offer
    {
        $offer = Offer::create($attrs + ['store_id' => $this->store->id, 'applies_to' => 'order', 'active' => true, 'priority' => 0]);
        foreach ($targets as $target) {
            OfferItem::create(['offer_id' => $offer->id, 'role' => 'target'] + $target);
        }
        foreach ($tiers as $i => $tier) {
            OfferTier::create(['offer_id' => $offer->id, 'position' => $i] + $tier);
        }

        return $offer;
    }

    /**
     * The scenario's offers - Kurta 20 % (an item offer) and a Belt free from ₹999 (a reward) - plus either a coupon (PCT10,
     * issued to the customer; it holds the order-discount slot) or ₹300 off from ₹3,000 (an order-discount offer). Returns
     * the coupon code, or null.
     */
    private function scenario(string $kind): ?string
    {
        $this->offer(['name' => 'Kurta 20%', 'type' => 'percent_off', 'applies_to' => 'categories', 'discount_value' => 20], [['category_id' => $this->kurtaCat->id]]);
        $this->offer(['name' => 'Free belt', 'type' => 'order_reward'], [], [['min_order_value' => 999, 'reward_product_id' => $this->beltP->id,
            'reward_price' => 0, 'reward_qty' => 1]]);
        if ($kind === 'order offer') {
            $this->offer(['name' => '300 off', 'type' => 'amount_off'], [], [['min_order_value' => 3000, 'discount_value' => 300]]);

            return null;
        }
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'PCT10', 'code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10,
            'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);

        return 'PCT10';
    }

    /** Kurta A (an item offer), a Saree, a Red Lehenga (a variant: the variants lock) and the Belt as a reward line. */
    private function lines(int $kurtaQty): array
    {
        return [
            ['product_id' => $this->kurtaA->id, 'variant_id' => null, 'qty' => $kurtaQty, 'unit_price' => 599],
            ['product_id' => $this->sareeOne->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 1999],
            ['product_id' => $this->lehenga->id, 'variant_id' => $this->lehRed->id, 'qty' => 1, 'unit_price' => 2499],
            ['product_id' => $this->beltP->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 99.5, 'reward' => true],
        ];
    }

    /** A delivered order's form payload, with the fingerprint the offers preview gives for it ($order: the order being edited). */
    private function payload(array $items, ?string $coupon, ?Order $order = null): array
    {
        $fingerprint = app(OrderOfferPricing::class)->price($this->store, $items, $coupon, null, [], now(), $order ? Order::findOrFail($order->id) : null,
            false, 'delivered')['fingerprint'];

        return $this->orderPayload($items, ['coupon_code' => $coupon, 'status' => 'delivered', 'offers_fingerprint' => $fingerprint]);
    }

    /**
     * Runs $request and returns [the statements of the first transaction it opens (BEGIN .. its end), how that transaction
     * ended, the number of transactions begun, the tables its queries asked to lock (in order)].
     */
    private function record(callable $request): array
    {
        $connection = DB::connection();
        $grammar = new class($connection) extends SQLiteGrammar {
            public array $locks = [];

            protected function compileLock(Builder $query, $value)
            {
                $this->locks[] = $query->from;

                return parent::compileLock($query, $value);
            }
        };
        $log = [];
        Event::listen(TransactionBeginning::class, function () use (&$log) { $log[] = 'BEGIN'; });
        Event::listen(TransactionCommitted::class, function () use (&$log) { $log[] = 'COMMIT'; });
        Event::listen(TransactionRolledBack::class, function () use (&$log) { $log[] = 'ROLLBACK'; });
        DB::listen(function (QueryExecuted $q) use (&$log) { $log[] = $q->sql; });
        $original = $connection->getQueryGrammar();
        $connection->setQueryGrammar($grammar);
        try {
            $request();
        } finally {
            $connection->setQueryGrammar($original);
        }

        $start = array_search('BEGIN', $log, true);
        $this->assertNotFalse($start, 'the save runs in a transaction');
        $statements = [];
        for ($i = $start + 1; $i < count($log) && !in_array($log[$i], ['BEGIN', 'COMMIT', 'ROLLBACK'], true); $i++) {
            $statements[] = $log[$i];
        }

        return [$statements, $log[$i] ?? null, count(array_keys($log, 'BEGIN', true)), $grammar->locks];
    }

    private function first(array $statements, string $pattern): int
    {
        foreach ($statements as $i => $sql) {
            if (preg_match($pattern, $sql)) {
                return $i;
            }
        }

        return -1;
    }

    /** The positions of the statements matching $pattern. */
    private function all(array $statements, string $pattern): array
    {
        return array_keys(array_filter($statements, fn (string $sql) => (bool) preg_match($pattern, $sql)));
    }

    /** The windows of one order transaction (see the class doc). $firstLocks: the statements allowed before the products lock. */
    private function assertWindows(array $recorded, array $firstLocks, array $expectedLocks, string $label): void
    {
        [$statements, $end, $begins, $locks] = $recorded;
        $dump = "\n" . implode("\n", $statements);
        $this->assertSame(1, $begins, "{$label}: one transaction, no nested one");
        $this->assertSame('COMMIT', $end, $label);

        // before the stock-row locks: only the first lock(s)
        $products = $this->first($statements, self::PRODUCTS_LOCK);
        $variants = $this->first($statements, self::VARIANTS_LOCK);
        $this->assertSame(count($firstLocks), $products, "{$label}: what runs before the products lock{$dump}");
        foreach ($firstLocks as $i => $pattern) {
            $this->assertMatchesRegularExpression($pattern, $statements[$i], "{$label}: statement {$i}");
        }
        $this->assertGreaterThan($products, $variants, "{$label}: then the variants{$dump}");

        // the offers are read after the reservations (M6), which come after the stock-row locks
        $reservations = $this->first($statements, self::RESERVATIONS);
        $this->assertGreaterThan($variants, $reservations, "{$label}: the reservations read{$dump}");
        $reads = $this->all($statements, self::OFFER_READ);
        $this->assertNotEmpty($reads, "{$label}: the offers were read{$dump}");
        $this->assertGreaterThan($reservations, min($reads), "{$label}: every offer read after the reservations read{$dump}");

        // the order_offers writes, then the ledger - the ledger inserts are the last statements
        $writes = $this->all($statements, self::OFFER_WRITE);
        $ledger = $this->first($statements, self::LEDGER);
        $this->assertNotEmpty($writes, "{$label}: order_offers written{$dump}");
        $this->assertGreaterThan(-1, $ledger, "{$label}: a ledger row{$dump}");
        $this->assertLessThan($ledger, max($writes), "{$label}: the last order_offers write before the first stock_movements insert{$dump}");
        foreach (array_slice($statements, $ledger) as $sql) {
            $this->assertMatchesRegularExpression(self::LEDGER, $sql, "{$label}: only ledger inserts after the first one{$dump}");
        }

        // locks: the order flow's own rows, never an offer table
        $this->assertSame([], array_values(array_intersect($locks, self::OFFER_TABLES)), "{$label}: no lock on an offer table");
        $unique = array_values(array_unique($locks));
        sort($unique);
        sort($expectedLocks);
        $this->assertSame($expectedLocks, $unique, "{$label}: the tables locked");
        // Customers audit follow-ups #2 / #3B (lock contract updated with the user's approval, 2026-12-08): the customer row is
        // locked LAST - after every other lock of the transaction (OrderController::lockCustomerRow)
        $this->assertSame('customers', end($locks), "{$label}: the customer row is locked last");
    }

    // ------------------------------------------------------------------ the windows

    public static function scenarios(): array
    {
        return ['a coupon, an item offer and a reward' => ['coupon'], 'an order-discount offer, an item offer and a reward' => ['order offer']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scenarios')]
    public function test_creating_an_order_with_offers_keeps_the_statement_windows(string $kind): void
    {
        $coupon = $this->scenario($kind);
        $payload = $this->payload($this->lines(2), $coupon);
        $before = (int) Order::max('id');

        $recorded = $this->record(fn () => $this->post($this->s() . '/orders', $payload)->assertSessionHasNoErrors()->assertRedirect());

        $order = Order::where('id', '>', $before)->sole();
        $this->assertSame($kind === 'coupon' ? ['item', 'reward'] : ['item', 'order', 'reward'],
            OrderOffer::where('order_id', $order->id)->orderBy('position')->pluck('kind')->all());
        $this->assertWindows($recorded, [self::STORE_LOCK], $kind === 'coupon'
            ? ['store_locks', 'products', 'product_variants', 'coupon_issuances', 'customers'] : ['store_locks', 'products', 'product_variants', 'customers'], "create, {$kind}");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scenarios')]
    public function test_editing_an_order_with_offers_keeps_the_statement_windows(string $kind): void
    {
        $coupon = $this->scenario($kind);
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->payload($this->lines(2), $coupon))->assertSessionHasNoErrors();
        $order = Order::where('id', '>', $before)->sole();
        $kurtaRow = OrderOffer::where('order_id', $order->id)->where('kind', 'item')->sole();

        // Kurta A 2 -> 3 on the delivered order: a re-check (the Kurta row's amount changes: an order_offers write) and a net
        // stock change (a ledger row)
        $payload = $this->payload($this->lines(3), $coupon, $order);
        $recorded = $this->record(fn () => $this->put($this->s() . "/orders/{$order->id}", $payload)->assertSessionHasNoErrors()->assertRedirect());

        $this->assertSame(['239.60', '359.40'], [$kurtaRow->discount_amount, $kurtaRow->fresh()->discount_amount]);
        $this->assertWindows($recorded, [self::ORDER_LOCK, self::LINES_LOCK], $kind === 'coupon'
            ? ['orders', 'order_items', 'products', 'product_variants', 'coupon_issuances', 'customers'] : ['orders', 'order_items', 'products', 'product_variants', 'customers'],
            "edit, {$kind}");
    }

    // ------------------------------------------------------------------ the source

    public function test_no_offer_code_takes_a_lock_or_opens_a_transaction_and_the_controller_locks_only_in_its_lock_helpers(): void
    {
        foreach (['app/Services/OrderOfferPricing.php', 'app/Services/OrderOfferWriter.php', 'app/Support/OfferSnapshot.php', 'app/Services/OfferCalculator.php',
            'app/Support/OrderLineMatch.php'] as $file) {
            $source = file_get_contents(base_path($file));
            foreach (['lockForUpdate', 'sharedLock', '->lock(', 'DB::transaction', 'beginTransaction', 'DB::statement'] as $never) {
                $this->assertStringNotContainsString($never, $source, "{$file}: {$never}");
            }
        }

        $controller = file_get_contents(base_path('app/Http/Controllers/Vendor/OrderController.php'));
        $this->assertStringNotContainsString('sharedLock', $controller);
        preg_match_all('/^    (?:private|public|protected) function (\w+)\(/m', $controller, $found, PREG_OFFSET_CAPTURE);
        $methodAt = function (int $offset) use ($found): string {
            $name = '';
            foreach ($found[1] as [$method, $at]) {
                if ($at > $offset) {
                    break;
                }
                $name = $method;
            }

            return $name;
        };
        $where = function (string $needle) use ($controller, $methodAt): array {
            $methods = [];
            for ($at = strpos($controller, $needle); $at !== false; $at = strpos($controller, $needle, $at + 1)) {
                $methods[] = $methodAt($at);
            }
            $methods = array_values(array_unique($methods));
            sort($methods);

            return $methods;
        };
        // row locks only in the lock helpers: the frozen stock / order / store ones (M6, Issue #5), the coupon issuances' and -
        // Customers audit follow-ups #1 / #2 / #3B, added with the user's approval 2026-12-08 - the customer row's (taken last)
        $this->assertSame(['lockCouponToTakeBack', 'lockCustomerRow', 'lockIssuanceUsedBy', 'lockOrder', 'lockStockRows', 'lockStoreRow'], $where('->lockForUpdate()'));
        // one transaction per action - none in a helper, so none can be nested
        $this->assertSame(['destroy', 'duplicate', 'quickUpdate', 'store', 'update'], $where('DB::transaction(function'));
    }

    // ------------------------------------------------------------------ step 6: quickUpdate() on a provisional order (U1 / C1)

    /** A provisional order (offers applied while it was $status - draft or cancelled) of $customer, created through the form. */
    private function provisionalOrder(string $status, ?string $coupon, \App\Models\Customer $customer): Order
    {
        $items = $this->lines(2);
        $fingerprint = app(OrderOfferPricing::class)->price($this->store, $items, $coupon, null, [], now())['fingerprint'];
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->orderPayload($items, ['customer_id' => $customer->id, 'coupon_code' => $coupon, 'status' => $status,
            'offers_fingerprint' => $fingerprint]))->assertSessionHasNoErrors()->assertRedirect();
        $order = Order::where('id', '>', $before)->sole();
        $this->assertTrue($order->offers_provisional, "a {$status} order with offers is provisional");

        return $order;
    }

    public static function quickChanges(): array
    {
        return [
            'draft -> confirmed' => ['draft', 'confirmed', 'order offer'],
            'draft -> delivered (stock moves: the ledger)' => ['draft', 'delivered', 'order offer'],
            'cancelled -> confirmed (M1 takes the coupon back)' => ['cancelled', 'confirmed', 'coupon'],
        ];
    }

    /**
     * The order page confirming / delivering a provisional order whose offers all still run: the offers are read (plain reads,
     * no lock) after the stock locks and the reservations read (M6) and before the coupon code (M1); the flag is cleared inside
     * the status UPDATE; the coupon and ledger statements keep their places. Compared with the same change on an identical order
     * without the flag (another customer, so its stats change the same way): the same statements, less the two offer reads and
     * the flag in the UPDATE - no statement of its own.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('quickChanges')]
    public function test_confirming_a_provisional_order_from_the_order_page_keeps_the_statement_windows(string $from, string $to, string $kind): void
    {
        $coupon = $this->scenario($kind);
        if ($coupon) {
            CouponIssuance::create(['coupon_id' => Coupon::where('code', $coupon)->value('id'), 'customer_id' => $this->customer2->id, 'issued_at' => now(),
                'expires_at' => now()->addDays(30)]);
        }
        $order = $this->provisionalOrder($from, $coupon, $this->customer);
        $twin = $this->provisionalOrder($from, $coupon, $this->customer2);
        DB::table('orders')->where('id', $twin->id)->update(['offers_provisional' => false]); // the same order, without the flag
        $quick = fn (Order $o) => $this->patch($this->s() . "/orders/{$o->id}/quick", ['status' => $to, 'payment_status' => 'paid', 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $recorded = $this->record(fn () => $quick($order));
        $this->assertSame([$to, false], [$order->fresh()->status, $order->fresh()->offers_provisional]);
        [$statements, $end, $begins, $locks] = $recorded;
        $dump = "\n" . implode("\n", $statements);
        $this->assertSame(1, $begins, 'one transaction, no nested one');
        $this->assertSame('COMMIT', $end);

        // the order row and its lines, then its stock rows (a draft / cancelled order claims stock anew), then the reservations
        $this->assertMatchesRegularExpression(self::ORDER_LOCK, $statements[0]);
        $this->assertMatchesRegularExpression(self::LINES_LOCK, $statements[1]);
        $this->assertMatchesRegularExpression(self::PRODUCTS_LOCK, $statements[2]);
        $variants = $this->first($statements, self::VARIANTS_LOCK);
        $reservations = $this->first($statements, self::RESERVATIONS);
        $this->assertGreaterThan(2, $variants, $dump);
        $this->assertGreaterThan($variants, $reservations, "the reservations read{$dump}");

        // the offer reads: this order's rows, then their offers - after the reservations read
        $reads = $this->all($statements, self::OFFER_READ);
        $this->assertCount(2, $reads, $dump);
        $this->assertMatchesRegularExpression('/^select \* from "order_offers" where "order_offers"\."order_id" = \?/', $statements[$reads[0]]);
        $this->assertMatchesRegularExpression('/^select "id", "active", "starts_at", "ends_at" from "offers" where "store_id" = \?/', $statements[$reads[1]]);
        $this->assertGreaterThan($reservations, $reads[0], "every offer read after the reservations read{$dump}");

        // ONE UPDATE of the order, with the status and the cleared flag together, after the offer reads
        $updates = $this->all($statements, '/^update "orders"/');
        $this->assertCount(1, $updates, $dump);
        $this->assertMatchesRegularExpression('/ "status" = \?/', $statements[$updates[0]]);
        $this->assertMatchesRegularExpression('/"offers_provisional" = \?/', $statements[$updates[0]]);
        $this->assertGreaterThan(max($reads), $updates[0]);

        if ($coupon) {
            // M1 after the offer reads: the coupon copies read and locked before the UPDATE, the copy taken back redeemed after it
            $issuances = $this->all($statements, '/ from "coupon_issuances"/');
            $this->assertNotEmpty($issuances, $dump);
            $this->assertGreaterThan(max($reads), min($issuances), "the coupon after the offer reads{$dump}");
            $this->assertLessThan($updates[0], max($issuances), $dump);
            $this->assertGreaterThan($updates[0], $this->first($statements, '/^update "coupon_issuances"/'), "redeemed after the status UPDATE{$dump}");
        }
        if ($to === 'delivered') {
            // the stock moves after the UPDATE, and the ledger inserts are the last statements
            $ledger = $this->first($statements, self::LEDGER);
            $this->assertGreaterThan($updates[0], $this->first($statements, '/^update "(products|product_variants)" set "stock_qty"/'), $dump);
            $this->assertGreaterThan(-1, $ledger, $dump);
            foreach (array_slice($statements, $ledger) as $sql) {
                $this->assertMatchesRegularExpression(self::LEDGER, $sql, "only ledger inserts after the first one{$dump}");
            }
        } else {
            $this->assertSame(-1, $this->first($statements, self::LEDGER), 'no stock moves');
        }

        // locks: the order flow's own rows, never an offer table
        $this->assertSame([], array_values(array_intersect($locks, self::OFFER_TABLES)), 'no lock on an offer table');
        $unique = array_values(array_unique($locks));
        sort($unique);
        // (Customers audit follow-up #3B, contract updated with the user's approval 2026-12-08: the customer row, locked last)
        $expected = $coupon ? ['coupon_issuances', 'customers', 'order_items', 'orders', 'product_variants', 'products'] : ['customers', 'order_items', 'orders', 'product_variants', 'products'];
        $this->assertSame($expected, $unique);
        $this->assertSame('customers', end($locks), 'the customer row is locked last');

        // the same change on the order without the flag: no offer query, and otherwise the very same statements
        [$plain, $plainEnd] = $this->record(fn () => $quick($twin));
        $this->assertSame('COMMIT', $plainEnd);
        $this->assertSame([$to, false], [$twin->fresh()->status, $twin->fresh()->offers_provisional]);
        $this->assertSame([], $this->all($plain, self::OFFER_READ));
        $withoutOffers = array_values(array_map(fn (string $sql) => preg_replace('/"offers_provisional" = \?, |, "offers_provisional" = \?/', '', $sql),
            array_filter($statements, fn (string $sql) => !preg_match(self::OFFER_READ, $sql))));
        $this->assertSame($plain, $withoutOffers, 'no statement added: two plain reads, and the flag inside the status UPDATE');
    }

    public function test_the_step_6_and_7_offer_code_takes_no_lock_and_opens_no_transaction(): void
    {
        foreach (['app/Support/OfferUsage.php', 'app/Http/Controllers/Vendor/OrderOfferPreviewController.php'] as $file) {
            $source = file_get_contents(base_path($file));
            foreach (['lockForUpdate', 'sharedLock', '->lock(', 'DB::transaction', 'beginTransaction', 'DB::statement', '->insert(', '->update(', '->delete(',
                '->save(', '::create('] as $never) {
                $this->assertStringNotContainsString($never, $source, "{$file}: {$never}");
            }
        }
    }
}
