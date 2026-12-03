<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3: the order form's totals WITH offers equal what the server saves, to the paisa.
 *
 * tests/fixtures/order_offer_totals_parity.json is SHARED with tests/js/orderOfferTotals.test.mjs. For each case this test sets
 * the case up with real offers (and a coupon where it has one), asks the real offers preview (POST /orders/offers-preview, or
 * /orders/{order}/offers-preview for an edit) for the case's form exactly as Form.jsx sends it, and expects exactly the case's
 * "preview" (each line's offer, discount, reward mark and reward units; the order-discount offer); then saves the form through
 * the real controller (store(), and update() for an edit) with the preview's fingerprint, and expects exactly the case's
 * "expected" in the saved order. For an edit it also checks that the edit page sends exactly the case's "page" - what the
 * form starts from (the saved lines with their offer columns and GST rates, the order's offers, the tax mode). The JS test
 * feeds the same form and preview to resources/js/lib/orderTotals.js orderTotals({..., offers}) and expects the same totals,
 * so the form's totals and the saved order can only drift apart if one of the two tests fails.
 * Mirrors tests/Feature/OrderEditTotalsTest.php (N1, without offers), which shares tests/fixtures/order_totals_parity.json.
 */
class OrderOfferTotalsParityTest extends TestCase
{
    use StockLedgerFixtures;

    private const FIXTURE = __DIR__ . '/../fixtures/order_offer_totals_parity.json';

    /** sku => [product id, variant id or null] */
    private array $ids = [];

    /** product id => the catalog product's sku */
    private array $productSkus = [];

    /** category name => id */
    private array $categories = [];

    /** label => Offer */
    private array $offers = [];

    /** offer id => label */
    private array $labels = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->buildCatalog(self::fixture());
    }

    public static function fixture(): array
    {
        return json_decode(file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function parityCases(): array
    {
        $cases = [];
        foreach (self::fixture()['cases'] as $case) {
            $cases[$case['name']] = [$case['name']];
        }

        return $cases;
    }

    // ------------------------------------------------------------------------------------------------ the shared cases

    #[DataProvider('parityCases')]
    public function test_the_preview_and_the_saved_order_match_the_shared_fixture(string $name): void
    {
        $fixture = self::fixture();
        $case = collect($fixture['cases'])->firstWhere('name', $name);
        $this->setRates($case['rates']);
        $this->store->setSetting('prices_include_tax', $case['incl'] ? '1' : '0');
        foreach ($case['offers'] as $label) {
            $this->createOffer($label, $fixture['offers'][$label]);
        }
        $form = $case['create']['form'];
        if (!empty($form['coupon_code'])) {
            $this->issueCoupon($form['coupon_code'], $fixture['coupons'][$form['coupon_code']]);
        }

        // a new order: the preview of the form, then the save with the preview's fingerprint
        $preview = $this->postJson("{$this->s()}/orders/offers-preview", $this->previewBody($form))->assertOk()->json();
        $this->assertSame($this->expectedPreview($case['create']['preview']), $this->previewShape($preview, false), 'the new order\'s preview');
        $before = (int) Order::max('id');
        $this->post("{$this->s()}/orders", $this->payload($form, $preview['fingerprint']))->assertSessionHasNoErrors()->assertRedirect();
        $order = Order::where('id', '>', $before)->sole();
        $this->assertSame($case['create']['expected'], $this->saved($order), 'the saved new order');

        if (!isset($case['edit'])) {
            return;
        }

        // what changes between the save and the edit (offers, GST rates, the store's tax setting)
        $edit = $case['edit'];
        foreach ($edit['before']['offers'] ?? [] as $label => $changes) {
            $this->offers[$label]->update($changes);
        }
        $this->setRates($edit['before']['rates'] ?? [], false);
        if (array_key_exists('incl', $edit['before'])) {
            $this->store->setSetting('prices_include_tax', $edit['before']['incl'] ? '1' : '0');
        }

        // the edit page the form starts from, the preview of the edited form, then the save
        $props = $this->props("/orders/{$order->id}/edit");
        $this->assertSame($edit['page'], $this->pageData($props), 'the edit page');
        $preview = $this->postJson("{$this->s()}/orders/{$order->id}/offers-preview", $this->previewBody($edit['form']))->assertOk()->json();
        $this->assertSame($this->expectedPreview($edit['preview']), $this->previewShape($preview, true), 'the edit preview');
        if ($edit['preview']['kept']) {
            $this->assertSame($props['offersFingerprint'], $preview['fingerprint'], 'unchanged: the edit page\'s own fingerprint');
        }
        $this->put("{$this->s()}/orders/{$order->id}", $this->payload($edit['form'], $preview['fingerprint'], $props['orderVersion']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($edit['expected'], $this->saved($order), 'the saved edit');
    }

    public function test_the_fixture_only_uses_its_own_catalog_offers_and_coupons(): void
    {
        $fixture = self::fixture();
        $this->assertGreaterThanOrEqual(9, count($fixture['cases']));
        foreach ($fixture['cases'] as $case) {
            foreach ($case['offers'] as $label) {
                $this->assertArrayHasKey($label, $fixture['offers'], "{$case['name']}: offer {$label}");
            }
            foreach (array_filter([$case['create'], $case['edit'] ?? null]) as $step) {
                foreach ($step['form']['rows'] as $row) {
                    $this->assertArrayHasKey($row['sku'], $this->ids, "{$case['name']}: {$row['sku']}");
                }
                $this->assertCount(count($step['form']['rows']), $step['preview']['lines'], "{$case['name']}: one preview line per row");
                $this->assertCount(count($step['form']['rows']), $step['expected']['lines'], "{$case['name']}: one saved line per row");
                if (!empty($step['form']['coupon_code'])) {
                    $this->assertArrayHasKey($step['form']['coupon_code'], $fixture['coupons']);
                }
            }
        }
    }

    // ------------------------------------------------------------------------------------------------ helpers

    private function buildCatalog(array $fixture): void
    {
        foreach ($fixture['categories'] as $name) {
            $this->categories[$name] = Category::create(['store_id' => $this->store->id, 'name' => $name])->id;
        }
        foreach ($fixture['catalog'] as $sku => $item) {
            $category = $item['category'] === null ? null : $this->categories[$item['category']];
            if (isset($item['variants'])) {
                $product = $this->product(['name' => $item['name'], 'sku' => $sku, 'type' => 'variable', 'selling_price' => null, 'stock_qty' => 0,
                    'category_id' => $category]);
                foreach ($item['variants'] as $variantSku => $price) {
                    $variant = $this->variant($product, $variantSku, ['Option' => $variantSku], 1000);
                    $variant->update(['price' => $price]);
                    $this->ids[$variantSku] = [$product->id, $variant->id];
                }
            } else {
                $product = $this->product(['name' => $item['name'], 'sku' => $sku, 'selling_price' => $item['price'], 'stock_qty' => 1000,
                    'category_id' => $category]);
            }
            $this->ids[$sku] = [$product->id, null];
            $this->productSkus[$product->id] = $sku;
        }
    }

    /** The catalog's GST rates: the given ones, the rest 0 (or, with $resetOthers false, left as they are). */
    private function setRates(array $rates, bool $resetOthers = true): void
    {
        foreach ($this->productSkus as $productId => $sku) {
            if (array_key_exists($sku, $rates) || $resetOthers) {
                Product::whereKey($productId)->update(['tax_rate' => $rates[$sku] ?? 0]);
            }
        }
    }

    private function createOffer(string $label, array $def): void
    {
        $offer = Offer::create([
            'store_id' => $this->store->id, 'name' => $def['name'], 'type' => $def['type'], 'applies_to' => $def['applies_to'],
            'discount_value' => $def['discount_value'] ?? null, 'max_discount' => $def['max_discount'] ?? null, 'min_order_value' => $def['min_order_value'] ?? null,
            'buy_qty' => $def['buy_qty'] ?? null, 'get_qty' => $def['get_qty'] ?? null, 'get_applies_to' => $def['get_applies_to'] ?? null,
            'get_discount_percent' => $def['get_discount_percent'] ?? null, 'max_uses_per_order' => $def['max_uses_per_order'] ?? null,
            'active' => true, 'priority' => 0,
        ]);
        foreach ($def['targets'] ?? [] as $target) {
            OfferItem::create(['offer_id' => $offer->id, 'role' => 'target']
                + (isset($target['sku']) ? ['product_id' => $this->ids[$target['sku']][0]] : ['category_id' => $this->categories[$target['category']]]));
        }
        foreach ($def['tiers'] ?? [] as $i => $tier) {
            [$rewardProduct, $rewardVariant] = isset($tier['reward']) ? $this->ids[$tier['reward']] : [null, null];
            OfferTier::create(['offer_id' => $offer->id, 'position' => $i, 'min_order_value' => $tier['min_order_value'],
                'discount_value' => $tier['discount_value'] ?? null, 'reward_product_id' => $rewardProduct, 'reward_variant_id' => $rewardVariant,
                'reward_price' => $tier['reward_price'] ?? null, 'reward_qty' => $tier['reward_qty'] ?? null]);
        }
        $this->offers[$label] = $offer;
        $this->labels[$offer->id] = $label;
    }

    /** A coupon issued to the fixture customer. */
    private function issueCoupon(string $code, array $def): void
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $def['type'],
            'discount_value' => $def['value'], 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
    }

    /** A form row as Form.jsx submits it (orderOffers.js submittedOrderLine(): cleanOrderLine(), plus reward: true on a reward row). */
    private function line(array $row): array
    {
        [$productId, $variantId] = $this->ids[$row['sku']];
        $discount = (float) $row['line_discount_value'];

        return ['product_id' => $productId, 'variant_id' => $variantId, 'qty' => ((int) $row['qty']) ?: 1, 'unit_price' => (float) $row['unit_price'],
            'line_discount_type' => $discount > 0 ? $row['line_discount_type'] : null, 'line_discount_value' => $discount ?: 0]
            + (!empty($row['reward']) ? ['reward' => true] : []);
    }

    /** The offers preview's body as Form.jsx sends it (orderOffers.js offerPreviewBody()): the lines with their row keys, the slot, ... */
    private function previewBody(array $form): array
    {
        $value = (float) $form['discount_value'];
        $items = [];
        foreach ($form['rows'] as $i => $row) {
            $items[] = $this->line($row) + ['key' => "item_{$i}_1764670000000"];
        }

        return ['items' => $items, 'coupon_code' => $form['coupon_code'] ?: null, 'discount_type' => $value > 0 ? $form['discount_type'] : null,
            'discount_value' => $value ?: 0, 'removed_offer_ids' => [], 'recheck_offers' => false, 'status' => 'confirmed'];
    }

    /** What Form.jsx submits for the form while offers are live: the lines, the order fields and the offers fingerprint shown. */
    private function payload(array $form, string $fingerprint, ?string $orderVersion = null): array
    {
        $discount = (float) $form['discount_value'];

        return $this->orderPayload(array_map(fn (array $row) => $this->line($row), $form['rows']), [
            'status' => 'confirmed', 'notes' => 'offer parity',
            'discount_type' => $discount > 0 ? $form['discount_type'] : null, 'discount_value' => $discount ?: 0,
            'shipping_cost' => ((float) $form['shipping_cost']) ?: 0, 'coupon_code' => $form['coupon_code'] ?: null,
            'offers_fingerprint' => $fingerprint,
        ] + ($orderVersion !== null ? ['order_version' => $orderVersion] : []));
    }

    /** The part of a preview the parity is about: each line's offer (by label), discount, reward mark and units; the order offer. */
    private function previewShape(array $preview, bool $withKept): array
    {
        $label = fn ($id) => $id === null ? null : $this->labels[(int) $id];
        $shape = $withKept ? ['kept' => $preview['kept']] : [];

        return $shape + [
            'lines' => array_map(fn (array $l) => ['offer' => $label($l['offer_id']), 'discount' => (float) $l['discount'], 'reward' => $l['reward'],
                'reward_units' => $l['reward_units']], array_values($preview['lines'])),
            'order_offer' => $preview['order_offer']
                ? ['offer' => $label($preview['order_offer']['offer_id']), 'discount' => (float) $preview['order_offer']['discount']] : null,
        ];
    }

    /** The fixture's preview in previewShape()'s form (JSON writes 300.0 as 300). */
    private function expectedPreview(array $preview): array
    {
        $shape = array_key_exists('kept', $preview) ? ['kept' => $preview['kept']] : [];

        return $shape + [
            'lines' => array_map(fn (array $l) => ['offer' => $l['offer'], 'discount' => (float) $l['discount'], 'reward' => $l['reward'],
                'reward_units' => $l['reward_units']], $preview['lines']),
            'order_offer' => $preview['order_offer'] ? ['offer' => $preview['order_offer']['offer'], 'discount' => (float) $preview['order_offer']['discount']] : null,
        ];
    }

    /** The page props exactly as the browser receives them (JSON). */
    private function props(string $path): array
    {
        return json_decode(json_encode($this->get($this->s() . $path)->assertOk()->viewData('page')['props']), true);
    }

    /** The part of the edit page the form starts from, by SKU / label (ids differ between the PHP and JS tests). */
    private function pageData(array $props): array
    {
        $variantSkus = [];
        foreach ($this->ids as $sku => [, $variantId]) {
            if ($variantId) {
                $variantSkus[$variantId] = $sku;
            }
        }
        $rates = [];
        foreach ($props['products'] as $product) {
            if (isset($this->productSkus[$product['id']])) {
                $rates[$this->productSkus[$product['id']]] = $product['tax_rate'];
            }
        }
        ksort($rates);
        $order = $props['order'];
        $rows = collect($order['order_offers'])->keyBy('id');

        return [
            'prices_include_tax' => $props['settings']['prices_include_tax'],
            'rates' => $rates,
            'discount_type' => $order['discount_type'],
            'discount_value' => $order['discount_value'],
            'coupon_code' => $order['coupon_code'],
            'shipping_cost' => $order['shipping_cost'],
            'offer_discount_amount' => $order['offer_discount_amount'],
            'items' => array_map(fn (array $i) => [
                'sku' => $i['variant_id'] ? $variantSkus[$i['variant_id']] : $this->productSkus[$i['product_id']],
                'qty' => $i['qty'], 'unit_price' => $i['unit_price'], 'line_discount_type' => $i['line_discount_type'],
                'line_discount_value' => $i['line_discount_value'], 'tax_rate' => $i['tax_rate'],
                'offer' => $i['order_offer_id'] === null ? null : $this->labels[$rows[$i['order_offer_id']]['offer_id']],
                'offer_discount_amount' => $i['offer_discount_amount'], 'offer_units' => $i['offer_units'], 'is_reward' => $i['is_reward'],
            ], $order['items']),
            'order_offers' => array_map(fn (array $r) => ['offer' => $this->labels[$r['offer_id']], 'kind' => $r['kind'], 'name' => $r['name'],
                'discount_amount' => $r['discount_amount']], $order['order_offers']),
            'offers_active' => $props['offersActive'],
            'removed_offers' => $props['removedOffers'],
        ];
    }

    /** The saved order's totals and lines (id order), as the columns hold them. */
    private function saved(Order $order): array
    {
        $o = $order->fresh();

        return [
            'subtotal' => (string) $o->subtotal,
            'discount_amount' => (string) $o->discount_amount,
            'offer_discount_amount' => (string) $o->offer_discount_amount,
            'tax_total' => (string) $o->tax_total,
            'total' => (string) $o->total,
            'lines' => OrderItem::where('order_id', $o->id)->orderBy('id')->get()->map(fn (OrderItem $l) => [
                'line_total' => (string) $l->line_total, 'offer_discount_amount' => (string) $l->offer_discount_amount, 'tax_amount' => (string) $l->tax_amount,
            ])->all(),
        ];
    }
}
