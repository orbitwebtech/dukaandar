<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Services\PurchaseService;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P4 Purchase History on the product page (decisions D1-D3): the bills that bought the product - all four product
 * line types, converted expense lines too, never expense lines - newest bill date first, then the highest bill number,
 * at most 100 bills plus the total count, each bill with its own lines and their stored variant label. Only users with
 * purchases.read get it (checked on the server; everyone else gets null). Read-only, store-scoped, built only on a
 * full page load.
 * Bills for ordering / volume / cross-store cases are written directly with models (the history only reads them);
 * the line types themselves are created through the real purchase flows.
 */
class ProductPurchaseHistoryTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function historyOf(Product $product, ?User $as = null): ?array
    {
        return $this->props($this->actingAs($as ?? $this->owner)->get($this->s() . "/products/{$product->id}")->assertOk())['purchaseHistory'];
    }

    /**
     * [type, variant label, qty, unit cost, GST %, line total] of each line of a bill. The money fields are read back as
     * floats: the page arrives as JSON, where 5.0 and 5 are the same number (json_encode drops a zero fraction).
     */
    private function rows(array $bill): array
    {
        return array_map(fn ($l) => [$l['type'], $l['variant_label'], $l['qty'], (float) $l['cost'], (float) $l['gst_percent'], (float) $l['total']], $bill['lines']);
    }

    /**
     * A user with the sales role's default permissions (no purchases.read). The SQLite test schema skips the
     * migration that adds the 'sales' role value, so - as in the other tests - the row uses the employee role with the
     * sales permission set; the effective permissions are the same.
     */
    private function salesUser(string $email = 'sales@test.local'): User
    {
        return $this->member('employee', Permissions::defaultsFor('sales'), $email);
    }

    private function bill(string $date, ?string $supplier = 'Mehta Traders', ?Store $store = null): Purchase
    {
        return Purchase::create(['store_id' => ($store ?? $this->store)->id, 'recorded_by' => $this->owner->id, 'supplier' => $supplier,
            'purchase_date' => $date, 'subtotal' => 0, 'gst_amount' => 0, 'total' => 0]);
    }

    private function purchaseLine(Purchase $bill, Product $product, string $type, int $qty = 1, float $cost = 10, float $gst = 0, ?ProductVariant $variant = null, array $over = []): PurchaseItem
    {
        return PurchaseItem::create($over + [
            'purchase_id' => $bill->id, 'store_id' => $bill->store_id, 'group_no' => 1, 'sort_order' => 1, 'item_type' => $type,
            'product_id' => $product->id, 'variant_id' => $variant?->id, 'item_name' => $product->name,
            'variant_label' => $variant ? $variant->getAttributeLabel() : null, 'qty' => $qty, 'cost' => $cost, 'gst_percent' => $gst,
            'stock_applied' => $type === PurchaseItem::TYPE_EXPENSE ? 0 : $qty,
        ] + PurchaseService::lineTotals($qty, $cost, $gst));
    }

    private function member(string $role, ?array $permissions, string $email): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => ucfirst($role) . ' Member', 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    /** SQL run while $request executes. */
    private function sqlDuring(callable $request): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $request();

        return $sql;
    }

    // ------------------------------------------------------------------ 1-5: line types (real purchase flows)

    public function test_a_bill_that_created_a_simple_product_shows_as_created(): void
    {
        $purchase = $this->createPurchase([['mode' => 'new_simple', 'name' => 'Bought Mug', 'sku' => 'BMUG', 'qty' => 6, 'cost' => 30.5, 'selling_price' => 60.5, 'gst_percent' => 5]]);
        $history = $this->historyOf(Product::where('sku', 'BMUG')->sole());

        $this->assertSame(1, $history['total_bills']);
        $this->assertSame([$purchase->id, $purchase->id, now()->toDateString(), 'Ledger Supplier'],
            [$history['bills'][0]['id'], $history['bills'][0]['number'], $history['bills'][0]['purchase_date'], $history['bills'][0]['supplier']]);
        $this->assertSame([['created', null, 6, 30.5, 5.0, 192.15]], $this->rows($history['bills'][0]));
    }

    public function test_a_bill_that_created_a_variable_product_shows_each_variant_as_created(): void
    {
        $this->createPurchase([['mode' => 'new_variable', 'name' => 'Bought Kurti', 'gst_percent' => 12,
            'attributes' => [['name' => 'Size', 'values' => ['S', 'M']]],
            'variants' => [['attributes' => ['Size' => 'S'], 'qty' => 3, 'cost' => 200.5, 'selling_price' => 450.5],
                ['attributes' => ['Size' => 'M'], 'qty' => 2, 'cost' => 210, 'selling_price' => 460]]]]);
        $kurti = Product::where('name', 'Bought Kurti')->sole();
        $history = $this->historyOf($kurti);

        $this->assertSame([['created', 'Size: S', 3, 200.5, 12.0, 673.68], ['created', 'Size: M', 2, 210.0, 12.0, 470.4]], $this->rows($history['bills'][0]));
        $this->assertSame(PurchaseItem::where('product_id', $kurti->id)->orderBy('id')->pluck('variant_label')->all(),
            array_column($history['bills'][0]['lines'], 'variant_label'), 'the labels stored on the lines');
    }

    public function test_restocking_a_simple_product_shows_as_restock(): void
    {
        $this->createPurchase([$this->existingSimpleCard($this->shirt, 4, 45.5)]);

        $this->assertSame([['restock', null, 4, 45.5, 0.0, 182.0]], $this->rows($this->historyOf($this->shirt)['bills'][0]));
    }

    public function test_restocking_variants_shows_one_restock_row_per_variant(): void
    {
        $this->createPurchase([$this->existingVariableCard($this->saree, [[$this->red, 2, 150.75], [$this->blue, 1, 150.75]])]);

        $this->assertSame([['restock', 'Color: Red, Size: M', 2, 150.75, 0.0, 301.5], ['restock', 'Color: Blue, Size: M', 1, 150.75, 0.0, 150.75]],
            $this->rows($this->historyOf($this->saree)['bills'][0]));
    }

    public function test_an_expense_line_converted_to_a_product_shows_as_created(): void
    {
        $purchase = $this->createPurchase([['mode' => 'expense', 'name' => 'Packing tape', 'qty' => 2, 'cost' => 15.5, 'gst_percent' => 0]]);
        $expense = $purchase->items()->sole();
        $this->put($this->s() . "/purchases/{$purchase->id}", $this->purchasePayload([['mode' => 'new_simple', 'id' => $expense->id, 'name' => 'Tape Roll',
            'sku' => 'TAPE', 'qty' => 2, 'cost' => 15.5, 'selling_price' => 25.5, 'gst_percent' => 0]]))->assertSessionHasNoErrors();

        $history = $this->historyOf(Product::where('sku', 'TAPE')->sole());

        $this->assertSame([['created', null, 2, 15.5, 0.0, 31.0]], $this->rows($history['bills'][0]));
        $this->assertSame($expense->id, $history['bills'][0]['lines'][0]['id'], 'the same purchase line, converted from an expense');
    }

    // ------------------------------------------------------------------ 6-9: what is listed, and how

    public function test_expense_lines_are_never_listed(): void
    {
        $mixed = $this->createPurchase([['mode' => 'expense', 'name' => 'Courier charge', 'qty' => 1, 'cost' => 80, 'gst_percent' => 0],
            $this->existingSimpleCard($this->shirt, 3), $this->existingSimpleCard($this->cap, 2)]);
        $this->createPurchase([['mode' => 'expense', 'name' => 'Packing tape', 'qty' => 2, 'cost' => 15.5, 'gst_percent' => 0]]);
        // an expense line that (wrongly) carries the product id is still not a product line
        $this->purchaseLine($this->bill('2026-11-01'), $this->shirt, PurchaseItem::TYPE_EXPENSE, 9, 1);

        $history = $this->historyOf($this->shirt);

        $this->assertSame(1, $history['total_bills']);
        $this->assertSame($mixed->id, $history['bills'][0]['id']);
        $this->assertSame([['restock', null, 3, 45.5, 0.0, 136.5]], $this->rows($history['bills'][0]), 'only the shirt line - no expense, no cap');
    }

    public function test_lines_are_grouped_under_their_own_bill(): void
    {
        $older = $this->bill('2026-11-10');
        $this->purchaseLine($older, $this->saree, PurchaseItem::TYPE_EXISTING_VARIABLE, 2, 150, 0, $this->red, ['sort_order' => 1]);
        $this->purchaseLine($older, $this->saree, PurchaseItem::TYPE_EXISTING_VARIABLE, 1, 150, 0, $this->blue, ['sort_order' => 2]);
        $newer = $this->bill('2026-11-12', 'Shah Fabrics');
        $this->purchaseLine($newer, $this->saree, PurchaseItem::TYPE_EXISTING_VARIABLE, 4, 155, 0, $this->green);

        $bills = $this->historyOf($this->saree)['bills'];

        $this->assertSame([$newer->id, $older->id], array_column($bills, 'id'));
        $this->assertSame(['Color: Green, Size: L'], array_column($bills[0]['lines'], 'variant_label'));
        $this->assertSame(['Color: Red, Size: M', 'Color: Blue, Size: M'], array_column($bills[1]['lines'], 'variant_label'), 'in bill order');
        $this->assertSame(['Shah Fabrics', 'Mehta Traders'], array_column($bills, 'supplier'));
    }

    public function test_bill_details_and_line_values_are_exact_and_the_stored_variant_label_is_kept(): void
    {
        $bill = $this->bill('2026-11-05', 'Mehta Traders');
        $this->purchaseLine($bill, $this->saree, PurchaseItem::TYPE_EXISTING_VARIABLE, 3, 99.99, 18, $this->red, ['variant_label' => 'Colour: Ruby, Size: M']);

        $history = $this->historyOf($this->saree);

        $this->assertSame(['id' => $bill->id, 'number' => $bill->id, 'purchase_date' => '2026-11-05', 'supplier' => 'Mehta Traders'],
            array_intersect_key($history['bills'][0], array_flip(['id', 'number', 'purchase_date', 'supplier'])));
        $this->assertSame([['restock', 'Colour: Ruby, Size: M', 3, 99.99, 18.0, 353.96]], $this->rows($history['bills'][0]),
            'the label stored on the line, not the variant\'s current "Color: Red, Size: M" (D2)');
    }

    public function test_a_bill_without_a_supplier_is_listed_with_no_supplier(): void
    {
        $this->purchaseLine($this->bill('2026-11-02', null), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 1);
        $this->purchaseLine($this->bill('2026-11-03', '   '), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 1);

        $this->assertSame([null, null], array_column($this->historyOf($this->cap)['bills'], 'supplier'));
    }

    // ------------------------------------------------------------------ 10-13: order and the 100-bill cap (D3)

    public function test_the_newest_bills_come_first(): void
    {
        foreach (['2026-11-01', '2026-11-20', '2026-11-10'] as $date) {
            $this->purchaseLine($this->bill($date), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 1);
        }

        $this->assertSame(['2026-11-20', '2026-11-10', '2026-11-01'], array_column($this->historyOf($this->cap)['bills'], 'purchase_date'));
    }

    public function test_bills_of_the_same_date_are_ordered_by_bill_number_descending(): void
    {
        $ids = [];
        foreach (range(1, 3) as $i) {
            $bill = $this->bill('2026-11-15');
            $this->purchaseLine($bill, $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, $i);
            $ids[] = $bill->id;
        }

        $this->assertSame(array_reverse($ids), array_column($this->historyOf($this->cap)['bills'], 'number'));
    }

    public function test_only_the_latest_100_bills_are_sent_and_the_total_counts_all_101(): void
    {
        $ids = [];
        foreach (range(0, 100) as $i) { // 101 bills, two lines each (202 lines): the cap is on bills, not on lines
            $bill = $this->bill(now()->setDate(2026, 1, 1)->addDays($i)->toDateString());
            $this->purchaseLine($bill, $this->saree, PurchaseItem::TYPE_EXISTING_VARIABLE, 1, 150, 0, $this->red, ['sort_order' => 1]);
            $this->purchaseLine($bill, $this->saree, PurchaseItem::TYPE_EXISTING_VARIABLE, 1, 150, 0, $this->blue, ['sort_order' => 2]);
            $ids[] = $bill->id;
        }

        $history = $this->historyOf($this->saree);

        $this->assertSame(101, $history['total_bills']);
        $this->assertSame(100, $history['limit']);
        $this->assertCount(100, $history['bills']);
        $this->assertSame(array_reverse(array_slice($ids, 1)), array_column($history['bills'], 'id'), 'the oldest bill is the one left out');
        $this->assertSame(200, array_sum(array_map(fn ($b) => count($b['lines']), $history['bills'])), 'every line of the 100 bills');
    }

    // ------------------------------------------------------------------ 14-17: who may see it (server-side)

    public function test_owner_manager_and_employee_with_purchases_read_see_the_history(): void
    {
        $this->purchaseLine($this->bill('2026-11-05'), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 2);

        foreach ([$this->owner, $this->member('manager', null, 'manager@test.local'), $this->member('employee', null, 'employee@test.local')] as $user) {
            $history = $this->historyOf($this->cap, $user);
            $this->assertSame(1, $history['total_bills'], $user->email);
        }
    }

    public function test_a_sales_user_without_purchases_read_gets_null(): void
    {
        $this->purchaseLine($this->bill('2026-11-05'), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 2);

        $this->assertNull($this->historyOf($this->cap, $this->salesUser()));
    }

    public function test_custom_users_without_purchases_read_get_null(): void
    {
        $this->purchaseLine($this->bill('2026-11-05'), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 2);
        $writer = $this->member('employee', ['products.read', 'purchases.create', 'purchases.update', 'orders.read'], 'writer@test.local');
        $manager = $this->member('manager', ['products.read', 'products.update'], 'narrow-manager@test.local'); // a saved list replaces the role defaults

        $this->assertNull($this->historyOf($this->cap, $writer));
        $this->assertNull($this->historyOf($this->cap, $manager));
    }

    public function test_users_without_purchases_read_receive_no_supplier_or_cost_data(): void
    {
        $this->purchaseLine($this->bill('2026-11-05', 'Zebra Textiles Unique'), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 2, 777.77);
        $page = fn (User $u) => json_encode($this->actingAs($u)->get($this->s() . "/products/{$this->cap->id}")->assertOk()->viewData('page'));

        $sales = $page($this->salesUser());
        $this->assertStringNotContainsString('Zebra Textiles Unique', $sales);
        $this->assertStringNotContainsString('777.77', $sales);
        $this->assertStringContainsString('"purchaseHistory":null', $sales);

        $owner = $page($this->owner);
        $this->assertStringContainsString('Zebra Textiles Unique', $owner, 'the same page carries them for a user who may read purchases');
        $this->assertStringContainsString('777.77', $owner);
    }

    // ------------------------------------------------------------------ 18-19: store isolation

    public function test_lines_and_bills_of_another_store_never_appear(): void
    {
        $other = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Second', 'slug' => 'second', 'status' => 'active']);
        $mine = $this->bill('2026-11-01');
        $this->purchaseLine($mine, $this->shirt, PurchaseItem::TYPE_EXISTING_SIMPLE, 1);
        // inconsistent rows written outside the app: another store's bill and/or line pointing at this store's product
        $this->purchaseLine($this->bill('2026-11-20', 'Other Store Supplier', $other), $this->shirt, PurchaseItem::TYPE_EXISTING_SIMPLE, 5);
        $this->purchaseLine($this->bill('2026-11-21'), $this->shirt, PurchaseItem::TYPE_EXISTING_SIMPLE, 6, 10, 0, null, ['store_id' => $other->id]);
        $this->purchaseLine($this->bill('2026-11-22', 'Other Store Supplier', $other), $this->shirt, PurchaseItem::TYPE_EXISTING_SIMPLE, 7, 10, 0, null, ['store_id' => $this->store->id]);

        $history = $this->historyOf($this->shirt);

        $this->assertSame(1, $history['total_bills']);
        $this->assertSame([$mine->id], array_column($history['bills'], 'id'));
    }

    public function test_a_product_of_another_store_is_not_found(): void
    {
        $other = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Second', 'slug' => 'second', 'status' => 'active']);
        $foreign = $this->product(['name' => 'Foreign', 'sku' => 'FOREIGN'], $other);

        $this->get($this->s() . "/products/{$foreign->id}")->assertNotFound();
    }

    // ------------------------------------------------------------------ 20-22: archived pages, edits, partial reloads

    public function test_an_archived_product_page_shows_its_purchase_history(): void
    {
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->shirt, 4)]);
        $this->delete($this->s() . "/products/{$this->shirt->id}")->assertSessionHas('success');

        $props = $this->props($this->get($this->s() . "/products/{$this->shirt->id}")->assertOk());

        $this->assertTrue($props['archived']);
        $this->assertSame([$purchase->id], array_column($props['purchaseHistory']['bills'], 'id'));
    }

    public function test_saved_line_edits_show_the_current_saved_values(): void
    {
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->shirt, 4, 45.5)]);
        $line = $purchase->items()->sole();
        $this->put($this->s() . "/purchases/{$purchase->id}", $this->purchasePayload([['mode' => 'saved_product', 'id' => $line->id, 'qty' => 7, 'cost' => 50, 'gst_percent' => 5]]))
            ->assertSessionHasNoErrors();

        $this->assertSame([['restock', null, 7, 50.0, 5.0, 367.5]], $this->rows($this->historyOf($this->shirt)['bills'][0]));
    }

    public function test_stock_history_paging_does_not_rebuild_the_purchase_history(): void
    {
        $this->createPurchase([$this->existingSimpleCard($this->shirt, 4)]);
        $version = $this->get($this->s() . "/products/{$this->shirt->id}")->assertOk()->viewData('page')['version'];

        $response = null;
        $sql = $this->sqlDuring(function () use (&$response, $version) {
            $response = $this->get($this->s() . "/products/{$this->shirt->id}?movements_page=1", [
                'X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version,
                'X-Inertia-Partial-Component' => 'Vendor/Products/Show', 'X-Inertia-Partial-Data' => 'movements',
            ])->assertOk();
        });

        $this->assertArrayHasKey('movements', $response->json('props'));
        $this->assertArrayNotHasKey('purchaseHistory', $response->json('props'));
        $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_contains($q, 'purchase'))), 'no purchase query at all');
    }

    // ------------------------------------------------------------------ further checks

    public function test_the_page_only_reads_and_runs_the_same_three_purchase_queries_however_many_bills(): void
    {
        $this->purchaseLine($this->bill('2026-11-01'), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 1);
        $count = function () {
            $sql = $this->sqlDuring(fn () => $this->get($this->s() . "/products/{$this->cap->id}")->assertOk());
            $this->assertSame([], array_values(array_filter($sql, fn ($q) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $q))), 'nothing written');

            return count(array_filter($sql, fn ($q) => str_contains($q, 'purchase_items')));
        };
        $few = $count();
        foreach (range(2, 30) as $d) {
            $this->purchaseLine($this->bill(sprintf('2026-11-%02d', $d)), $this->cap, PurchaseItem::TYPE_EXISTING_SIMPLE, 1);
        }

        $this->assertSame(3, $few, 'count, latest bills, their lines');
        $this->assertSame(3, $count(), 'still three with 30 bills: no query per bill');
    }

    public function test_a_product_never_bought_has_an_empty_history_not_null(): void
    {
        $this->assertSame(['total_bills' => 0, 'limit' => 100, 'bills' => []], $this->historyOf($this->cap));
    }
}
