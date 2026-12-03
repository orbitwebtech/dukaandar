<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderOffer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Services\OrderOfferPricing;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3, step 7: the order form's offers preview - POST /store/{store}/orders/offers-preview (a new order, needs
 * orders.create) and POST /store/{store}/orders/{order}/offers-preview (an edit, needs orders.update), App\Http\Controllers\
 * Vendor\OrderOfferPreviewController. Read-only JSON from OrderOfferPricing::price() + previewPayload(): routes and
 * permissions (staff without offers.* included), this store only (orders, products, offers), no business write / no lock /
 * no transaction, the whitelist, lenient half-typed rows, the session flash kept (reflash) even on a 422, the fingerprint the
 * save then accepts, the KEPT path and the U1 forced re-check by the status sent.
 * Catalogue (as OrderOfferCreateTest): Kurta A ₹599, Kurta B ₹499, Kurta C ₹399 (category Kurta), Saree ₹1,999 (Saree),
 * Dupatta ₹249.50 (Dupatta), Belt ₹99.50 (no category), Lehenga (variable, Lehenga): Red ₹2,499, Blue ₹2,999; no GST.
 */
class OrderOfferPreviewTest extends TestCase
{
    use StockLedgerFixtures;

    private const OFFERS_CHANGED = 'The offers on this order changed after its totals were shown (an offer started, ended, was changed, switched off or removed). '
        . 'Nothing was saved. Check the updated offers and totals, then save again.';

    private const PAYLOAD_KEYS = ['fingerprint', 'kept', 'lines', 'item_offers', 'order_offer', 'reward', 'suggestions', 'warnings', 'not_applied',
        'saved_not_applied', 'ignored_lines', 'offer_names', 'removed_offers', 'errors', 'checked_at'];

    private Category $kurtaCat;
    private Category $sareeCat;
    private Product $a;
    private Product $sareeP;
    private Product $dupatta;
    private Product $belt;
    private Product $lehenga;
    private ProductVariant $lehRed;
    private int $n = 0;
    private int $members = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $cat = fn (string $name) => Category::create(['store_id' => $this->store->id, 'name' => $name]);
        $this->kurtaCat = $cat('Kurta');
        $this->sareeCat = $cat('Saree');
        $dupattaCat = $cat('Dupatta');
        $lehengaCat = $cat('Lehenga');
        $p = fn (string $name, $price, ?Category $c, array $over = []) => $this->product($over + ['name' => $name, 'sku' => strtoupper(str_replace(' ', '', $name)),
            'selling_price' => $price, 'category_id' => $c?->id]);
        $this->a = $p('Kurta A', 599, $this->kurtaCat);
        $this->sareeP = $p('Saree One', 1999, $this->sareeCat);
        $this->dupatta = $p('Dupatta One', 249.50, $dupattaCat);
        $this->belt = $p('Belt', 99.50, null);
        $this->lehenga = $p('Lehenga', null, $lehengaCat, ['type' => 'variable']);
        $this->lehRed = $this->variant($this->lehenga, 'LEH-RED', ['Color' => 'Red']);
        $this->lehRed->update(['price' => 2499]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    private function offer(array $attrs, array $targets = [], array $tiers = []): Offer
    {
        $offer = Offer::create($attrs + ['store_id' => $this->store->id, 'name' => 'Offer ' . (++$this->n), 'applies_to' => 'order', 'active' => true, 'priority' => 0]);
        foreach ($targets as $t) {
            OfferItem::create(['offer_id' => $offer->id, 'role' => 'target'] + $t);
        }
        foreach ($tiers as $i => $t) {
            OfferTier::create(['offer_id' => $offer->id, 'position' => $i] + $t);
        }

        return $offer->fresh();
    }

    private function kurta20(): Offer
    {
        return $this->offer(['name' => 'Kurta 20%', 'type' => 'percent_off', 'applies_to' => 'categories', 'discount_value' => 20],
            [['category_id' => $this->kurtaCat->id]]);
    }

    /** Scenario M's offers: Kurta 20 %, ₹300 off from ₹3,000, a Belt free from ₹999. Returns [kurta, tiers, belt]. */
    private function scenarioOffers(): array
    {
        return [
            $this->kurta20(),
            $this->offer(['name' => '300 off', 'type' => 'amount_off'], [], [['min_order_value' => 3000, 'discount_value' => 300]]),
            $this->offer(['name' => 'Free belt', 'type' => 'order_reward'], [], [['min_order_value' => 999, 'reward_product_id' => $this->belt->id,
                'reward_price' => 0, 'reward_qty' => 1]]),
        ];
    }

    /** An order line as the order form submits it. */
    private function item(Product $p, int $qty, $price = null, ?ProductVariant $v = null, array $over = []): array
    {
        return $over + ['product_id' => $p->id, 'variant_id' => $v?->id, 'qty' => $qty, 'unit_price' => $price ?? (float) ($v?->price ?? $p->selling_price)];
    }

    /** Scenario M's lines: Kurta A × 2, Saree × 2, the Belt (reward), a Red Lehenga. */
    private function scenarioLines(): array
    {
        return [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->item($this->belt, 1, null, null, ['reward' => true]),
            $this->item($this->lehenga, 1, null, $this->lehRed)];
    }

    private function stockUp(): void
    {
        DB::table('products')->where('store_id', $this->store->id)->where('type', 'simple')->update(['stock_qty' => 100]);
        DB::table('product_variants')->where('store_id', $this->store->id)->update(['stock_qty' => 100]);
    }

    /** An order created through the form, its fingerprint worked out by price() (the save's own check is what is tested elsewhere). */
    private function created(array $items, array $over = []): Order
    {
        $this->stockUp();
        $fingerprint = app(OrderOfferPricing::class)->price($this->store, $items, $over['coupon_code'] ?? null, $over['discount_value'] ?? null,
            $over['removed_offer_ids'] ?? [], now())['fingerprint'];
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->orderPayload($items, $over + ['status' => 'confirmed', 'payment_status' => 'pending',
            'offers_fingerprint' => $fingerprint]))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->sole();
    }

    private function previewNew(array $body): TestResponse
    {
        return $this->postJson($this->s() . '/orders/offers-preview', $body);
    }

    private function previewEdit(Order $order, array $body): TestResponse
    {
        return $this->postJson($this->s() . "/orders/{$order->id}/offers-preview", $body);
    }

    /** A member of the store's organization with a role and (null: the role's defaults) these permissions. */
    private function member(string $role, ?array $permissions): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Member ' . (++$this->members), 'email' => "member{$this->members}@test.local", 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    /** The order's lines as the edit form submits them again: in id order, reward lines marked. */
    private function resubmit(Order $order): array
    {
        return $order->items()->orderBy('id')->get()->map(fn (OrderItem $l) => [
            'product_id' => $l->product_id, 'variant_id' => $l->variant_id, 'qty' => $l->qty, 'unit_price' => $l->unit_price,
            'line_discount_type' => $l->line_discount_type, 'line_discount_value' => $l->line_discount_value,
        ] + ($l->is_reward ? ['reward' => true] : []))->all();
    }

    /** What the edit form submits for the order as it is now (the edit page's version, fingerprint and removed offers), then $over. */
    private function editForm(Order $order, array $over = []): array
    {
        $o = Order::findOrFail($order->id);
        $props = $this->props($this->get($this->s() . "/orders/{$order->id}/edit")->assertOk());

        return $over + ['customer_id' => $o->customer_id, 'sales_user_id' => $this->owner->id, 'order_date' => $o->order_date->toDateString(),
            'items' => $this->resubmit($o), 'payment_method' => $o->payment_method, 'payment_status' => $o->payment_status, 'status' => $o->status,
            'notes' => $o->notes, 'discount_type' => $o->discount_type, 'discount_value' => (float) $o->discount_value,
            'shipping_cost' => (float) $o->shipping_cost, 'coupon_code' => $o->coupon_code, 'order_version' => $props['orderVersion'],
            'offers_fingerprint' => $props['offersFingerprint'], 'removed_offer_ids' => array_column($props['removedOffers'], 'offer_id')];
    }

    /** The preview body the edit form sends for $form: its lines (with the rows' own keys), slot, removed offers, re-check and status. */
    private function editBody(array $form, array $over = []): array
    {
        $items = [];
        foreach ($form['items'] as $i => $line) {
            $items[] = $line + ['key' => "item_{$i}_1764000000000"];
        }

        return $over + ['items' => $items, 'coupon_code' => $form['coupon_code'], 'discount_type' => $form['discount_type'],
            'discount_value' => $form['discount_value'], 'removed_offer_ids' => $form['removed_offer_ids'], 'status' => $form['status']];
    }

    /** The order's order_offers rows by position: [kind, offer_id, name, discount_amount]. */
    private function offerRows(Order $order): array
    {
        return OrderOffer::where('order_id', $order->id)->orderBy('position')->get()
            ->map(fn (OrderOffer $r) => [$r->kind, $r->offer_id, $r->name, $r->discount_amount])->all();
    }

    /** [the SQL statements, the tables the queries asked to lock, the transactions begun] while $run runs. */
    private function watch(callable $run): array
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
        $statements = [];
        $transactions = 0;
        $recording = true;
        DB::listen(function (QueryExecuted $q) use (&$statements, &$recording) {
            if ($recording) {
                $statements[] = $q->sql;
            }
        });
        $connection->getEventDispatcher()->listen(TransactionBeginning::class, function () use (&$transactions, &$recording) {
            if ($recording) {
                $transactions++;
            }
        });
        $original = $connection->getQueryGrammar();
        $connection->setQueryGrammar($grammar);
        try {
            $run();
        } finally {
            $connection->setQueryGrammar($original);
            $recording = false;
        }

        return [$statements, $grammar->locks, $transactions];
    }

    // ================================================================== routes and permissions

    public function test_the_preview_routes_and_who_may_use_them(): void
    {
        $this->kurta20();
        $order = $this->created([$this->item($this->a, 1)]);
        $this->assertSame(url('/store/ledger-store/orders/offers-preview'), route('orders.offers-preview', ['store' => $this->store->slug]));
        $this->assertSame(url("/store/ledger-store/orders/{$order->id}/offers-preview"),
            route('orders.offers-preview.edit', ['store' => $this->store->slug, 'order' => $order->id]));
        $body = ['items' => [$this->item($this->a, 1)]];

        // the owner: both
        $this->previewNew($body)->assertOk()->assertJsonPath('item_offers.0.name', 'Kurta 20%');
        $this->previewEdit($order, $body)->assertOk()->assertJsonPath('kept', true);

        // a member who may only edit orders: the edit preview only
        $this->actingAs($this->member('employee', ['orders.read', 'orders.update']));
        $this->previewNew($body)->assertForbidden()->assertJsonPath('message', 'Missing permission: orders.create');
        $this->previewEdit($order, $body)->assertOk()->assertJsonPath('item_offers.0.discount', 119.8);
        // a member who may only create orders: the new order preview only
        $this->actingAs($this->member('employee', ['orders.read', 'orders.create']));
        $this->previewNew($body)->assertOk();
        $this->previewEdit($order, $body)->assertForbidden()->assertJsonPath('message', 'Missing permission: orders.update');
        // neither
        $this->actingAs($this->member('employee', ['orders.read']));
        $this->previewNew($body)->assertForbidden();
        $this->previewEdit($order, $body)->assertForbidden();
        // POST only: a GET of the new order path is the order page of an order that doesn't exist (never the preview), and the
        // edit path answers no other method
        $this->actingAs($this->owner);
        $this->getJson($this->s() . '/orders/offers-preview')->assertNotFound();
        $this->getJson($this->s() . "/orders/{$order->id}/offers-preview")->assertStatus(405);
    }

    public function test_staff_without_the_offers_permission_can_preview_names_and_savings_only(): void
    {
        [$kurta] = $this->scenarioOffers();
        $order = $this->created([$this->item($this->a, 2)]);
        $employee = $this->member('employee', null); // the employee role's defaults: orders, no offers.*
        $this->assertFalse($employee->hasPermission($this->store, 'offers.read'));
        $this->actingAs($employee);

        $payload = $this->previewNew(['items' => $this->scenarioLines()])->assertOk()->json();
        $this->assertSame(self::PAYLOAD_KEYS, array_keys($payload));
        $this->assertSame([['offer_id' => $kurta->id, 'name' => 'Kurta 20%', 'type' => 'percent_off', 'discount' => 239.6, 'lines' => ['0' => 239.6],
            'units' => [], 'saved' => false]], $payload['item_offers']);
        // (whole amounts come out of the JSON as whole numbers)
        $this->assertSame(300, $payload['order_offer']['discount']);
        $this->assertSame([99.5, 0, 999], [$payload['reward']['discount'], $payload['reward']['special_price'], $payload['reward']['tier_min']]);
        $this->previewEdit($order, ['items' => $this->resubmit($order), 'status' => 'confirmed'])->assertOk()->assertJsonPath('kept', true);
    }

    // ================================================================== this store only

    public function test_another_stores_order_a_deleted_order_and_another_stores_products_and_offers(): void
    {
        $kurta = $this->kurta20();
        $body = ['items' => [$this->item($this->a, 2)]];
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        $siblingCustomer = Customer::create(['store_id' => $sibling->id, 'name' => 'Meera', 'whatsapp' => '919999999993']);
        $theirs = Order::create(['store_id' => $sibling->id, 'order_number' => 'ORD-0001', 'customer_id' => $siblingCustomer->id,
            'order_date' => now()->toDateString(), 'status' => 'confirmed', 'subtotal' => 10, 'total' => 10]);
        $theirProduct = $this->product(['name' => 'Sibling Kurta', 'sku' => 'SIBKURTA', 'selling_price' => 500, 'category_id' => $this->kurtaCat->id], $sibling);
        $theirOffer = Offer::create(['store_id' => $sibling->id, 'name' => 'Sibling 90%', 'type' => 'percent_off', 'applies_to' => 'order',
            'discount_value' => 90, 'active' => true]);

        // another store's order (even one this user may open in its own store): not found here
        $this->previewEdit($theirs, $body)->assertNotFound();
        $this->postJson("/store/sibling/orders/{$theirs->id}/offers-preview", $body)->assertOk()->assertJsonPath('item_offers', []);
        // a deleted order: not found
        $order = $this->created([$this->item($this->a, 2)]);
        $this->delete($this->s() . "/orders/{$order->id}")->assertSessionHas('success');
        $this->previewEdit($order, $body)->assertNotFound()->assertJsonStructure(['message']);

        // another store's product is ignored (never priced, never named); another store's offer id in removed_offer_ids is
        // neither applied nor named, and not kept as removed
        $payload = $this->previewNew(['items' => [$this->item($theirProduct, 1), $this->item($this->a, 2)], 'removed_offer_ids' => [$theirOffer->id]])
            ->assertOk()->json();
        $this->assertSame(['0' => 'unknown_product'], $payload['ignored_lines']);
        $this->assertSame([], $payload['removed_offers']);
        $this->assertSame([(string) $kurta->id => 'Kurta 20%'], $payload['offer_names']);
        $this->assertSame([['offer_id' => $kurta->id, 'name' => 'Kurta 20%', 'type' => 'percent_off', 'discount' => 239.6, 'lines' => ['1' => 239.6],
            'units' => [], 'saved' => false]], $payload['item_offers']);
        $this->assertNull($payload['order_offer'], "the sibling's 90 % never applies");
        $this->assertStringNotContainsString('Sibling', json_encode($payload));
    }

    // ================================================================== read-only, whitelist, lenient

    public function test_the_preview_writes_nothing_locks_nothing_and_opens_no_transaction(): void
    {
        [$kurta, $tiers] = $this->scenarioOffers();
        $order = $this->created($this->scenarioLines(), ['status' => 'draft']);
        $form = $this->editForm($order);
        $changed = $form;
        $changed['items'][0]['qty'] = 3;
        $before = [];
        foreach (['orders', 'order_items', 'order_offers', 'offers', 'offer_tiers', 'offer_items', 'products', 'product_variants', 'stock_movements',
            'customers', 'coupons', 'coupon_issuances'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        [$statements, $locks, $transactions] = $this->watch(function () use ($order, $form, $changed, $tiers) {
            $this->previewNew(['items' => $this->scenarioLines(), 'removed_offer_ids' => [$tiers->id]])->assertOk();
            $this->previewEdit($order, $this->editBody($form))->assertOk()->assertJsonPath('kept', true);                         // KEPT
            $this->previewEdit($order, $this->editBody($changed))->assertOk()->assertJsonPath('kept', false);                     // RE-CHECK
            $this->previewEdit($order, $this->editBody($form, ['recheck_offers' => true]))->assertOk()->assertJsonPath('kept', false);
            $this->previewEdit($order, $this->editBody($form, ['status' => 'confirmed']))->assertOk()->assertJsonPath('kept', false); // U1
            $this->previewNew(['items' => 'not a list'])->assertStatus(422);
        });

        $writes = array_values(array_filter($statements, fn (string $sql) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql)
            && !preg_match('/"(sessions|cache|cache_locks)"/', $sql)));
        $this->assertSame([], $writes, 'no business write');
        $this->assertSame([], $locks, 'no locking read');
        $this->assertSame(0, $transactions, 'no transaction');
        $this->assertNotEmpty(array_filter($statements, fn (string $sql) => str_contains($sql, 'from "offers"')), 'the offers were read');
        foreach ($before as $table => $rows) {
            $this->assertSame($rows, DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), "{$table} unchanged");
        }
    }

    public function test_the_preview_is_a_whitelist_without_costs_or_terms_and_its_maps_are_json_objects(): void
    {
        [$kurta, $tiers, $belt] = $this->scenarioOffers();
        $order = $this->created($this->scenarioLines());

        foreach (['new' => $this->previewNew(['items' => $this->scenarioLines()]), 'edit' => $this->previewEdit($order, ['items' => $this->resubmit($order)])]
            as $label => $response) {
            $response->assertOk()->assertHeader('Content-Type', 'application/json');
            $json = $response->getContent();
            $this->assertSame(self::PAYLOAD_KEYS, array_keys($response->json()), $label);
            foreach (['cost_price', 'unit_cost', '"terms"', 'stock_qty', 'selling_price', '"totals"', '"models"', 'store_id', '"targets"', '"tiers"'] as $never) {
                $this->assertStringNotContainsString($never, $json, "{$label}: {$never} never goes out");
            }
            // maps are objects ({} when empty), lists are lists
            foreach (['"saved_not_applied":{}', '"errors":{}', '"ignored_lines":{}', '"lines":{"0":{', '"suggestions":[', '"removed_offers":[]'] as $fragment) {
                $this->assertStringContainsString($fragment, $json, "{$label}: {$fragment}");
            }
            $decoded = json_decode($json);
            foreach (['lines', 'not_applied', 'saved_not_applied', 'ignored_lines', 'offer_names', 'errors'] as $map) {
                $this->assertIsObject($decoded->{$map}, "{$label}: {$map}");
            }
            $this->assertIsObject($decoded->reward->lines);
            $this->assertEquals((object) [$kurta->id => 'Kurta 20%', $tiers->id => '300 off', $belt->id => 'Free belt'], $decoded->offer_names);
        }
        // R4 shows in the preview's errors too: a reward line with a line discount
        $lines = $this->scenarioLines();
        $lines[2] += ['line_discount_type' => 'flat', 'line_discount_value' => 10];
        $this->previewNew(['items' => $lines])->assertOk()
            ->assertJsonPath('errors', ['items.2.line_discount_value' => OrderOfferPricing::REWARD_WITH_LINE_DISCOUNT]);
        // ... and Q6: a reward line the order doesn't earn
        $this->previewNew(['items' => [$this->item($this->a, 1), $this->item($this->belt, 1, null, null, ['reward' => true])]])->assertOk()
            ->assertJsonPath('errors', ['items.1.reward' => OrderOfferPricing::REWARD_NOT_EARNED]);
    }

    public function test_half_typed_rows_are_no_error_and_a_malformed_request_is_a_json_422(): void
    {
        $kurta = $this->kurta20();
        $payload = $this->previewNew(['items' => [
            ['key' => 'item_1_1764000000001', 'product_id' => null, 'variant_id' => null, 'qty' => 1, 'unit_price' => '', 'line_discount_type' => 'flat',
                'line_discount_value' => ''],                                                                  // a new, empty row
            ['key' => 'item_2_1764000000002', 'product_id' => $this->a->id, 'variant_id' => null, 'qty' => '', 'unit_price' => '599'],  // qty being typed
            ['key' => 'item_3_1764000000003', 'product_id' => $this->a->id, 'qty' => 2, 'unit_price' => 'abc'],
            ['key' => 'item_4_1764000000004', 'product_id' => $this->a->id, 'qty' => '2', 'unit_price' => '599.', 'line_discount_type' => 'percent',
                'line_discount_value' => null],                                                                // "599." is a number
            ['key' => 'item_5_1764000000005', 'product_id' => $this->lehenga->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 2499], // no variant yet
            ['product_id' => 999999, 'qty' => 1, 'unit_price' => 10],                                            // no key, unknown product
        ], 'discount_value' => '', 'coupon_code' => '', 'removed_offer_ids' => null, 'recheck_offers' => null, 'status' => null])->assertOk()->json();
        $this->assertSame(['0' => 'invalid_price', '1' => 'invalid_quantity', '2' => 'invalid_price', '5' => 'unknown_product'], $payload['ignored_lines']);
        // the complete Kurta row gets its offer (2 × 599 × 20 % = 239.60), keyed by its position
        $this->assertSame(['3' => 239.6], $payload['item_offers'][0]['lines']);
        $this->assertSame([3, 4], array_map('intval', array_keys($payload['lines'])));
        $this->assertSame((string) $kurta->id, (string) array_key_first($payload['offer_names']));
        // nothing typed yet
        $this->previewNew(['items' => []])->assertOk()->assertJsonPath('fingerprint', OrderOfferPricing::NO_OFFERS)->assertJsonPath('item_offers', []);

        // a malformed request: a JSON 422 with the field errors
        $line = $this->item($this->a, 1);
        foreach ([
            'no items' => [[], 'items'],
            'items not a list' => [['items' => 'abc'], 'items'],
            'a row not a list' => [['items' => ['abc']], 'items.0'],
            '1,001 rows' => [['items' => array_fill(0, 1001, $line)], 'items'],
            'a key too long' => [['items' => [['key' => str_repeat('k', 65)] + $line]], 'items.0.key'],
            'removed ids not numbers' => [['items' => [$line], 'removed_offer_ids' => ['abc']], 'removed_offer_ids.0'],
            '101 removed ids' => [['items' => [$line], 'removed_offer_ids' => range(1, 101)], 'removed_offer_ids'],
            'recheck not a boolean' => [['items' => [$line], 'recheck_offers' => 'yes'], 'recheck_offers'],
            'an unknown status' => [['items' => [$line], 'status' => 'shipped'], 'status'],
            'a coupon not a string' => [['items' => [$line], 'coupon_code' => ['X']], 'coupon_code'],
        ] as $label => [$body, $field]) {
            $this->previewNew($body)->assertStatus(422)->assertJsonValidationErrors([$field])->assertJsonStructure(['message', 'errors']);
        }
    }

    // ================================================================== the flash, the fingerprint, KEPT and U1

    public function test_the_flash_message_of_the_page_is_kept_even_when_the_preview_is_refused(): void
    {
        $this->kurta20();
        $order = $this->created([$this->item($this->a, 2)]);      // redirects with "Order created successfully."
        $this->assertSame('Order created successfully.', session('success'));
        // the form's previews run before the order page loads: one refused (422), one answered - both keep the message
        $this->previewNew(['items' => 'not a list'])->assertStatus(422);
        $this->previewNew(['items' => [$this->item($this->a, 1)]])->assertOk();
        $this->previewEdit($order, ['items' => 'not a list'])->assertStatus(422);
        $page = $this->props($this->get($this->s() . "/orders/{$order->id}")->assertOk());
        $this->assertSame('Order created successfully.', $page['flash']['success'], 'the page still shows the message');
        // shown once: any other request then uses it up, as always
        $this->assertNull($this->props($this->get($this->s() . "/orders/{$order->id}")->assertOk())['flash']['success']);
    }

    public function test_the_previews_fingerprint_is_the_one_the_save_accepts(): void
    {
        [$kurta, $tiers, $belt] = $this->scenarioOffers();
        $this->stockUp();
        $lines = $this->scenarioLines();

        // a new order: the preview's fingerprint, then the save
        $preview = $this->previewNew(['items' => $lines])->assertOk()->json();
        $this->assertNotSame(OrderOfferPricing::NO_OFFERS, $preview['fingerprint']);
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->orderPayload($lines, ['offers_fingerprint' => $preview['fingerprint']]))->assertSessionHasNoErrors();
        $order = Order::where('id', '>', $before)->sole();
        $this->assertSame(['7455.40', '300.00', '7155.40'], [$order->subtotal, $order->offer_discount_amount, $order->total]);

        // with a manual order discount (the order offer gives way, D3) and a removed offer
        $preview = $this->previewNew(['items' => $lines, 'discount_type' => 'flat', 'discount_value' => 100, 'removed_offer_ids' => [$kurta->id]])->json();
        $this->assertSame([['offer_id' => $kurta->id, 'name' => 'Kurta 20%']], $preview['removed_offers']);
        $this->post($this->s() . '/orders', $this->orderPayload($lines, ['discount_type' => 'flat', 'discount_value' => 100, 'removed_offer_ids' => [$kurta->id],
            'offers_fingerprint' => $preview['fingerprint']]))->assertSessionHasNoErrors();
        $second = Order::where('id', '>', $order->id)->sole();
        // 1,198 + 3,998 + 0 + 2,499 = 7,695; ₹100 off; the Belt still free
        $this->assertSame(['7695.00', '100.00', '0.00', '7595.00', [$kurta->id]], [$second->subtotal, $second->discount_amount, $second->offer_discount_amount,
            $second->total, $second->removed_offer_ids]);

        // an edit: Kurta A 2 -> 3 on the first order, previewed then saved
        $form = $this->editForm($order);
        $form['items'][0]['qty'] = 3;
        $preview = $this->previewEdit($order, $this->editBody($form))->assertOk()->json();
        $this->assertFalse($preview['kept']);
        $this->put($this->s() . "/orders/{$order->id}", ['offers_fingerprint' => $preview['fingerprint']] + $form)->assertSessionHasNoErrors();
        // the saved offers on their saved terms: Kurta A 3 × 599 × 20 % = 359.40; the order offer and the Belt kept
        $this->assertSame([['item', $kurta->id, 'Kurta 20%', '359.40'], ['order', $tiers->id, '300 off', '300.00'], ['reward', $belt->id, 'Free belt', '99.50']],
            $this->offerRows($order));

        // a preview from before an offer started is refused by the save (the new offer would apply to the Saree lines)
        $form = $this->editForm($order);
        $form['items'][1]['qty'] = 3;
        $stale = $this->previewEdit($order, $this->editBody($form))->json('fingerprint');
        $this->offer(['name' => 'Saree 10%', 'type' => 'percent_off', 'applies_to' => 'products', 'discount_value' => 10], [['product_id' => $this->sareeP->id]]);
        $this->put($this->s() . "/orders/{$order->id}", ['offers_fingerprint' => $stale] + $form)->assertRedirect();
        $this->assertSame(self::OFFERS_CHANGED, session('error'));
        $this->assertSame('2', (string) OrderItem::where('order_id', $order->id)->where('product_id', $this->sareeP->id)->value('qty'), 'nothing saved');
    }

    public function test_the_edit_preview_keeps_the_saved_offers_and_its_status_forces_the_u1_re_check(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $kurta = $this->kurta20();
        $saree = $this->offer(['name' => 'Saree 10%', 'type' => 'percent_off', 'applies_to' => 'products', 'discount_value' => 10],
            [['product_id' => $this->sareeP->id]]);
        $draft = $this->created([$this->item($this->a, 2), $this->item($this->sareeP, 1)], ['status' => 'draft']);
        $this->assertTrue($draft->offers_provisional);
        Carbon::setTestNow('2026-12-10 12:30:00');
        $kurta->update(['active' => false]);
        $form = $this->editForm($draft);

        // unchanged, still a draft: KEPT - the saved offers as saved, the edit page's own fingerprint
        $kept = $this->previewEdit($draft, $this->editBody($form))->assertOk()->json();
        $this->assertTrue($kept['kept']);
        $this->assertSame($form['offers_fingerprint'], $kept['fingerprint']);
        $this->assertSame([['Kurta 20%', 239.6, true], ['Saree 10%', 199.9, true]],
            array_map(fn (array $o) => [$o['name'], $o['discount'], $o['saved']], $kept['item_offers']));
        $this->assertSame([], $kept['saved_not_applied']);
        // "Re-check offers": judged again, the saved offers on their saved terms (switched off since, the Kurta one still applies)
        $recheck = $this->previewEdit($draft, $this->editBody($form, ['recheck_offers' => true]))->json();
        $this->assertFalse($recheck['kept']);
        $this->assertSame(['Kurta 20%', 'Saree 10%'], array_column($recheck['item_offers'], 'name'));

        // being confirmed (U1): a provisional order's offers must still run - the Kurta one is dropped
        $confirm = $this->previewEdit($draft, $this->editBody($form, ['status' => 'confirmed']))->json();
        $this->assertFalse($confirm['kept']);
        $this->assertSame([(string) $kurta->id => OrderOfferPricing::OFFER_NOT_RUNNING], $confirm['saved_not_applied']);
        $this->assertSame([['Saree 10%', 199.9, true]], array_map(fn (array $o) => [$o['name'], $o['discount'], $o['saved']], $confirm['item_offers']));
        $this->assertSame('Kurta 20%', $confirm['offer_names'][(string) $kurta->id], 'named as saved');
        // saved with that fingerprint: as previewed - 1,198 + 1,799.10, no longer provisional
        $this->put($this->s() . "/orders/{$draft->id}", ['status' => 'confirmed', 'offers_fingerprint' => $confirm['fingerprint']] + $form)
            ->assertSessionHasNoErrors();
        $this->assertSame([['item', $saree->id, 'Saree 10%', '199.90']], $this->offerRows($draft));
        $this->assertSame(['2997.10', 'confirmed', false], [$draft->fresh()->subtotal, $draft->fresh()->status, $draft->fresh()->offers_provisional]);
    }

    /**
     * Review P678-PREVIEW-1: the lines keep the positions they were sent in, whichever rows carry the form's row key - a row
     * without a key before keyed rows must not move behind them (the fingerprint, the KEPT match and the engine read the
     * lines in order). New order: every key shape prices to the save's fingerprint and that fingerprint saves. Edit: an
     * unchanged order with a keyless first row stays on the KEPT path with the edit page's fingerprint, and saves.
     */
    public function test_rows_keep_their_submitted_positions_whatever_rows_carry_a_key(): void
    {
        $this->scenarioOffers();
        $lines = $this->scenarioLines();
        $server = app(OrderOfferPricing::class)->price($this->store, $lines, null, null, [], now())['fingerprint'];
        $this->assertNotSame('none', $server);

        $keyed = array_map(fn (array $l, int $i) => $l + ['key' => "item_{$i}_1764000000000"], $lines, array_keys($lines));
        $shapes = ['all keyed' => $keyed, 'no keys' => $lines];
        $shapes['reward row keyless'] = $keyed;
        unset($shapes['reward row keyless'][2]['key']);
        $shapes['first row keyless'] = $keyed;
        unset($shapes['first row keyless'][0]['key']);
        $shapes['first and third keyless'] = $keyed;
        unset($shapes['first and third keyless'][0]['key'], $shapes['first and third keyless'][2]['key']);
        $shapes['first key null'] = $keyed;
        $shapes['first key null'][0]['key'] = null;

        $fingerprints = [];
        foreach ($shapes as $name => $items) {
            $json = $this->previewNew(['items' => $items])->assertOk()->json();
            $this->assertSame(['0', '1', '2', '3'], array_map('strval', array_keys($json['lines'])), $name);
            $this->assertSame($server, $json['fingerprint'], $name);
            $fingerprints[$name] = $json['fingerprint'];
        }

        $this->stockUp();
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->orderPayload($lines, ['status' => 'confirmed', 'payment_status' => 'pending',
            'offers_fingerprint' => $fingerprints['first and third keyless']]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, Order::where('id', '>', $before)->count());

        $order = $this->created([$this->item($this->a, 2), $this->item($this->sareeP, 1)]);
        $form = $this->editForm($order);
        $body = $this->editBody($form);
        unset($body['items'][0]['key']);
        $json = $this->previewEdit($order, $body)->assertOk()->json();
        $this->assertTrue($json['kept']);
        $this->assertSame($form['offers_fingerprint'], $json['fingerprint']);
        $this->put($this->s() . "/orders/{$order->id}", ['offers_fingerprint' => $json['fingerprint']] + $form)->assertSessionHasNoErrors();
    }
}
