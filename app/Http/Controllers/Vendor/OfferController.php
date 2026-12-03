<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\OfferService;
use App\Support\OfferUsage;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;

/**
 * Offers Phase 1: the store's offers - list, create, edit, activate / deactivate, delete (permission `offers.*`, checked on
 * every route by store.can). The rules live in App\Services\OfferService. Offers Phase 3: orders apply them
 * (App\Services\OrderOfferPricing), and the list shows how many orders used each one (App\Support\OfferUsage).
 */
class OfferController extends Controller
{
    private const RELATIONS = ['targets.product', 'targets.category', 'getTargets.product', 'getTargets.category', 'tiers.rewardProduct', 'tiers.rewardVariant'];

    public function __construct(private OfferService $offers)
    {
    }

    public function index(Request $request, Store $store)
    {
        $search = trim((string) $request->input('search', ''));
        $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
        $now = now();

        $offers = $store->offers()
            ->with(self::RELATIONS)
            ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
        // Offers Phase 3 (Q13): how many orders used each offer of this page - one query for the page
        $uses = OfferUsage::counts($store, $offers->getCollection()->modelKeys());
        $offers->through(fn (Offer $offer) => $this->listRow($offer, $now, $uses));

        return Inertia::render('Vendor/Offers/Index', [
            'offers' => $offers,
            'filters' => ['search' => $search],
        ]);
    }

    public function create(Store $store)
    {
        return Inertia::render('Vendor/Offers/Form', [
            'products' => $this->pickerProducts($store, null),
            'categories' => $this->pickerCategories($store),
        ]);
    }

    public function store(Request $request, Store $store)
    {
        $this->offers->save($store, $this->offers->validated($request, $store));

        // F1 (as for coupons): without offers.read the list is closed to this user - back to a new offer form, with the confirmation
        return redirect()->route($request->user()->hasPermission($store, 'offers.read') ? 'offers.index' : 'offers.create')
            ->with('success', 'Offer created.');
    }

    public function edit(Store $store, Offer $offer)
    {
        $offer->load(['targets', 'getTargets', 'tiers']);

        return Inertia::render('Vendor/Offers/Form', [
            'offer' => $this->formOffer($offer),
            'products' => $this->pickerProducts($store, $offer),
            'categories' => $this->pickerCategories($store),
        ]);
    }

    public function update(Request $request, Store $store, Offer $offer)
    {
        $this->offers->save($store, $this->offers->validated($request, $store, $offer), $offer);

        if (!$request->user()->hasPermission($store, 'offers.read')) {
            return redirect()->route('offers.edit', $offer)->with('success', 'Offer updated.');
        }

        return redirect()->route('offers.index')->with('success', 'Offer updated.');
    }

    public function toggle(Store $store, Offer $offer)
    {
        $offer->update(['active' => !$offer->active]);

        return back()->with('success', $offer->active ? 'Offer activated.' : 'Offer deactivated.');
    }

    public function destroy(Store $store, Offer $offer)
    {
        $this->offers->delete($offer);

        return back()->with('success', 'Offer deleted.');
    }

    // ------------------------------------------------------------------ page data

    /**
     * One row of the offer list: the settings, a plain description of the selection and tiers, the status and problems - and
     * (Offers Phase 3) how many orders used it ($uses: OfferUsage::counts() for the page).
     */
    private function listRow(Offer $offer, $now, array $uses = []): array
    {
        return [
            'id' => $offer->id,
            'name' => $offer->name,
            'description' => $offer->description,
            'type' => $offer->type,
            'applies_to' => $offer->applies_to,
            'discount_value' => self::money($offer->discount_value),
            'max_discount' => self::money($offer->max_discount),
            'min_order_value' => self::money($offer->min_order_value),
            'buy_qty' => $offer->buy_qty,
            'get_qty' => $offer->get_qty,
            'get_applies_to' => $offer->get_applies_to,
            'get_discount_percent' => self::money($offer->get_discount_percent),
            'max_uses_per_order' => $offer->max_uses_per_order,
            'starts_at' => $offer->starts_at?->format('Y-m-d H:i'),
            'ends_at' => $offer->ends_at?->format('Y-m-d H:i'),
            'active' => $offer->active,
            'priority' => $offer->priority,
            'status' => $offer->statusAt($now),
            'problems' => $this->offers->problems($offer),
            'targets' => $this->itemRows($offer->targets),
            'get_targets' => $this->itemRows($offer->getTargets),
            // P5 Quantity Tiers: a quantity tier is sent as [min_qty, discount_value]; order-value tiers exactly as before
            'tiers' => $offer->tiers->map(fn (OfferTier $tier) => $tier->min_qty !== null ? self::quantityTier($tier) : [
                'min_order_value' => self::money($tier->min_order_value),
                'discount_value' => self::money($tier->discount_value),
                'reward_name' => $tier->rewardProduct
                    ? $tier->rewardProduct->name . ($tier->rewardVariant ? ' (' . $tier->rewardVariant->getAttributeLabel() . ')' : '')
                    : null,
                'reward_price' => self::money($tier->reward_price),
                'reward_qty' => $tier->reward_qty,
            ])->all(),
            'uses' => (int) ($uses[$offer->id] ?? 0),
        ];
    }

    private function itemRows(Collection $items): array
    {
        return $items->map(fn (OfferItem $item) => $item->product_id
            ? ['kind' => 'product', 'id' => $item->product_id, 'name' => $item->product?->name]
            : ['kind' => 'category', 'id' => $item->category_id, 'name' => $item->category?->name])->all();
    }

    /** The edit form's values (dates as the datetime-local inputs take them). */
    private function formOffer(Offer $offer): array
    {
        $ids = fn (Collection $items, string $column) => $items->pluck($column)->filter()->map(fn ($id) => (int) $id)->values()->all();

        return [
            'id' => $offer->id,
            'name' => $offer->name,
            'description' => $offer->description,
            'type' => $offer->type,
            'applies_to' => $offer->applies_to,
            'discount_value' => self::money($offer->discount_value),
            'max_discount' => self::money($offer->max_discount),
            'min_order_value' => self::money($offer->min_order_value),
            'product_ids' => $ids($offer->targets, 'product_id'),
            'category_ids' => $ids($offer->targets, 'category_id'),
            'buy_qty' => $offer->buy_qty,
            'get_qty' => $offer->get_qty,
            'get_applies_to' => $offer->get_applies_to,
            'get_product_ids' => $ids($offer->getTargets, 'product_id'),
            'get_category_ids' => $ids($offer->getTargets, 'category_id'),
            'get_discount_percent' => self::money($offer->get_discount_percent),
            'max_uses_per_order' => $offer->max_uses_per_order,
            'tiers' => $offer->tiers->map(fn (OfferTier $tier) => $tier->min_qty !== null ? self::quantityTier($tier) : [ // P5 Quantity Tiers
                'min_order_value' => self::money($tier->min_order_value),
                'discount_value' => self::money($tier->discount_value),
                'reward_product_id' => $tier->reward_product_id,
                'reward_variant_id' => $tier->reward_variant_id,
                'reward_price' => self::money($tier->reward_price),
                'reward_qty' => $tier->reward_qty,
            ])->all(),
            'starts_at' => $offer->starts_at?->format('Y-m-d\TH:i'),
            'ends_at' => $offer->ends_at?->format('Y-m-d\TH:i'),
            'priority' => $offer->priority,
            'active' => $offer->active,
        ];
    }

    /**
     * The products the form can choose from: this store's, not archived - plus, when editing, the archived ones the offer
     * already has (shown marked, so they can stay or be removed). No purchase costs. Variants only for variable products.
     */
    private function pickerProducts(Store $store, ?Offer $offer): array
    {
        $kept = $offer
            ? $offer->targets->concat($offer->getTargets)->pluck('product_id')->concat($offer->tiers->pluck('reward_product_id'))->filter()->unique()->values()->all()
            : [];

        return Product::withTrashed()
            ->where('store_id', $store->id)
            ->where(fn ($query) => $query->whereNull('deleted_at')->when($kept, fn ($q) => $q->orWhereIn('id', $kept)))
            ->with(['variants' => fn ($query) => $query->orderBy('id')])
            ->orderBy('name')
            ->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'type' => $product->type,
                'status' => $product->status,
                'archived' => $product->trashed(),
                'price' => self::money($product->selling_price),
                'variants' => $product->type === 'variable'
                    ? $product->variants->map(fn (ProductVariant $variant) => [
                        'id' => $variant->id,
                        'label' => $variant->getAttributeLabel(),
                        'sku' => $variant->sku,
                        'price' => self::money($variant->price),
                    ])->all()
                    : [],
            ])->all();
    }

    private function pickerCategories(Store $store): array
    {
        return $store->categories()->orderBy('name')->get(['id', 'name'])
            ->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])->all();
    }

    private static function money($value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    /** P5 Quantity Tiers: a quantity tier for the list and the form - from how many items, and its % / ₹ off each. */
    private static function quantityTier(OfferTier $tier): array
    {
        return ['min_qty' => (int) $tier->min_qty, 'discount_value' => self::money($tier->discount_value)];
    }
}
