<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Store;
use App\Services\PurchaseService;
use App\Support\FiniteNumber;
use App\Support\ProductImages;
use App\Support\ProductPriceLimits;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;

class PurchaseController extends Controller
{
    public function __construct(private PurchaseService $purchases)
    {
    }

    public function index(Request $request, Store $store)
    {
        $search = $request->input('search');
        $from = $request->input('from');
        $to = $request->input('to');

        $filter = function ($q) use ($search, $from, $to) {
            if ($search) {
                $q->where(function ($q) use ($search) {
                    $q->where('supplier', 'like', "%{$search}%")
                      ->orWhere('product_name', 'like', "%{$search}%")
                      ->orWhereHas('items', fn ($i) => $i->where('item_name', 'like', "%{$search}%"));
                });
            }
            if ($from) $q->whereDate('purchase_date', '>=', $from);
            if ($to) $q->whereDate('purchase_date', '<=', $to);
        };

        $query = $store->purchases()
            ->with([
                'recorder:id,name',
                'items:id,purchase_id,group_no,sort_order,item_type,item_name,product_id,qty,cost,gst_percent',
                'items.product' => fn ($q) => $q->withTrashed()->select('id', 'sku', 'deleted_at'), // archived products keep their SKU in the list (P3)
            ])
            ->orderByDesc('purchase_date')
            ->orderByDesc('id');
        $filter($query);

        $purchases = $query->paginate($request->input('per_page', 25))->withQueryString()
            ->through(fn (Purchase $p) => $this->listRow($p));

        $totalsQuery = $store->purchases();
        $filter($totalsQuery);

        return Inertia::render('Vendor/Purchases/Index', [
            'purchases' => $purchases,
            'filters' => $request->only(['search', 'from', 'to']),
            'summary' => [
                'filtered_total' => (float) (clone $totalsQuery)->sum('total'),
                'filtered_gst' => (float) (clone $totalsQuery)->sum('gst_amount'),
                'this_month_total' => (float) $store->purchases()
                    ->whereMonth('purchase_date', now()->month)
                    ->whereYear('purchase_date', now()->year)
                    ->sum('total'),
                'count' => (int) (clone $totalsQuery)->count(),
            ],
        ]);
    }

    public function create(Store $store)
    {
        return Inertia::render('Vendor/Purchases/Form', [
            'categories' => $store->categories()->orderBy('name')->get(['id', 'name']),
            'attributeSuggestions' => $this->purchases->attributeSuggestions($store),
            'limits' => ProductPriceLimits::forPurchaseForm(), // product price limits, applied by the item cards
        ]);
    }

    public function store(Request $request, Store $store)
    {
        [$header, $cards] = $this->validatedPayload($request);

        $this->purchases->create($store, $request->user(), $header, $cards);

        return redirect()->route('purchases.index')->with('success', 'Purchase recorded.');
    }

    public function show(Store $store, Purchase $purchase)
    {
        $this->purchases->ensureItems($purchase);
        $purchase->load('recorder:id,name');

        return Inertia::render('Vendor/Purchases/Show', [
            'purchase' => $this->headerData($purchase),
            'cards' => $this->cards($purchase),
            'canDelete' => !$purchase->hasProductItems(),
        ]);
    }

    public function edit(Store $store, Purchase $purchase)
    {
        $this->purchases->ensureItems($purchase);

        return Inertia::render('Vendor/Purchases/Form', [
            'purchase' => $this->headerData($purchase) + $this->legacyFormFields($purchase),
            'cards' => $this->cards($purchase),
            'categories' => $store->categories()->orderBy('name')->get(['id', 'name']),
            'attributeSuggestions' => $this->purchases->attributeSuggestions($store),
            'limits' => ProductPriceLimits::forPurchaseForm(),
        ]);
    }

    public function update(Request $request, Store $store, Purchase $purchase)
    {
        [$header, $cards] = $this->validatedPayload($request, $purchase);

        $this->purchases->update($store, $purchase, $header, $cards, $request->user());

        return redirect()->route('purchases.index')->with('success', 'Purchase updated.');
    }

    public function destroy(Store $store, Purchase $purchase)
    {
        try {
            $this->purchases->delete($purchase);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        // Deleted from its own view/edit page: that page no longer exists, so go to the list.
        // From the list, go back to it (keeps search filters and page).
        $previous = parse_url(url()->previous(), PHP_URL_PATH) ?? '';
        if (preg_match('#/purchases/' . $purchase->id . '(/edit)?/?$#', $previous)) {
            return redirect()->route('purchases.index')->with('success', 'Purchase deleted.');
        }

        return back()->with('success', 'Purchase deleted.');
    }

    /**
     * Existing-product picker: this store's simple (Phase 6a) and variable (Phase 6b) products
     * matching a name, SKU or barcode (for variable products also a VARIANT's SKU / barcode),
     * active or draft. Exact SKU / barcode matches come first and are flagged, so a barcode scan
     * can be picked automatically; a variant code match also returns that variant's id.
     * Variable products come with all their variants. Anyone who can add purchase items may search.
     */
    public function productSearch(Request $request, Store $store)
    {
        $this->authorizePicker($request, $store);

        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json(['products' => []]);
        }
        $code = mb_strtolower($q);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $codeSql = 'LOWER(TRIM(barcode)) = ? OR LOWER(TRIM(sku)) = ?';

        $products = Product::where('store_id', $store->id)
            ->whereIn('type', ['simple', 'variable'])
            ->where(function ($w) use ($like, $store) {
                $w->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', 'like', $like)
                  ->orWhereHas('variants', fn ($v) => $v->where('store_id', $store->id)
                      ->where(fn ($c) => $c->where('sku', 'like', $like)->orWhere('barcode', 'like', $like)));
            })
            ->with(['category:id,name', 'variants' => fn ($v) => $v->where('store_id', $store->id)->orderBy('id')])
            ->orderByRaw("CASE WHEN $codeSql OR EXISTS (SELECT 1 FROM product_variants pv WHERE pv.product_id = products.id AND pv.store_id = ? AND (LOWER(TRIM(pv.barcode)) = ? OR LOWER(TRIM(pv.sku)) = ?)) THEN 0 ELSE 1 END",
                [$code, $code, $store->id, $code, $code])
            ->orderBy('name')
            ->limit(20)
            ->get();

        return response()->json([
            'products' => $products->map(fn (Product $p) => $this->pickerProduct($p, $code))->values(),
        ]);
    }

    /**
     * Duplicate-name shortcut (Phase 6c): this store's products whose name equals the given name,
     * trimmed and case-insensitive, i.e. exactly the names PurchaseService rejects for a NEW product.
     * Same product data as the picker, so the card can switch to "existing product" with it.
     * Other stores' products are never returned. The server-side duplicate check stays the authority.
     */
    public function productNameMatch(Request $request, Store $store)
    {
        $this->authorizePicker($request, $store);

        $name = mb_strtolower(trim((string) $request->query('name', '')));
        if ($name === '') {
            return response()->json(['products' => []]);
        }

        $products = Product::where('store_id', $store->id)
            ->whereIn('type', ['simple', 'variable'])
            ->whereRaw('LOWER(TRIM(name)) = ?', [$name])
            ->with(['category:id,name', 'variants' => fn ($v) => $v->where('store_id', $store->id)->orderBy('id')])
            ->orderBy('id')
            ->limit(5)
            ->get();

        return response()->json([
            'products' => $products->map(fn (Product $p) => $this->pickerProduct($p, null))->values(),
        ]);
    }

    /** Anyone who can add purchase items may use the product picker endpoints. */
    private function authorizePicker(Request $request, Store $store): void
    {
        $user = $request->user();
        abort_unless($user->hasPermission($store, 'purchases.create') || $user->hasPermission($store, 'purchases.update'), 403);
    }

    /** One product as the picker sees it (variants included for variable products). */
    private function pickerProduct(Product $p, ?string $code): array
    {
        $isCode = fn ($row) => $code !== null
            && (mb_strtolower(trim((string) $row->barcode)) === $code || mb_strtolower(trim((string) $row->sku)) === $code);
        $matchedVariant = $p->type === 'variable' ? $p->variants->first($isCode) : null;

        return [
            'id' => $p->id,
            'type' => $p->type,
            'name' => $p->name,
            'sku' => $p->sku,
            'barcode' => $p->barcode,
            'status' => $p->status,
            'category' => $p->category?->name,
            'stock_qty' => (int) $p->stock_qty,
            'cost_price' => $p->cost_price !== null ? (float) $p->cost_price : null,
            'selling_price' => $p->selling_price !== null ? (float) $p->selling_price : null,
            'tax_rate' => (float) $p->tax_rate,
            'image' => ProductImages::mainThumb($p), // P5: Main Image thumbnail (or original), null without images
            'exact' => $isCode($p) || $matchedVariant !== null,
            'matched_variant_id' => $matchedVariant?->id,
            'variants' => $p->type === 'variable' ? $p->variants->map(fn (ProductVariant $v) => [
                'id' => $v->id,
                'label' => PurchaseService::variantLabel(is_array($v->getAttribute('attributes')) ? $v->getAttribute('attributes') : []),
                'attributes' => $v->getAttribute('attributes'),
                'sku' => $v->sku,
                'barcode' => $v->barcode,
                'stock_qty' => (int) $v->stock_qty,
                'cost_price' => $v->cost_price !== null ? (float) $v->cost_price : null,
                'selling_price' => (float) $v->price,
            ])->values() : null,
        ];
    }

    // ------------------------------------------------------------------

    /**
     * Header + cards. Also accepts the legacy single-item payload (product_name, qty, cost, gst_percent)
     * sent by the current form until the multi-item form ships, mapping it to one expense card.
     */
    private function validatedPayload(Request $request, ?Purchase $purchase = null): array
    {
        if (!$request->has('items') && $request->has('product_name')) {
            return $this->legacyPayload($request, $purchase);
        }

        $data = $request->validate([
            'supplier' => 'nullable|string|max:255',
            'purchase_date' => 'required|date',
            'notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1|max:100',
            'items.*' => 'required|array',
            'items.*.mode' => 'required|in:' . implode(',', PurchaseService::MODES),
        ]);

        $header = ['supplier' => $data['supplier'] ?? null, 'purchase_date' => $data['purchase_date'], 'notes' => $data['notes'] ?? null];

        return [$header, array_values($request->input('items'))];
    }

    private function legacyPayload(Request $request, ?Purchase $purchase): array
    {
        $data = $request->validate([
            'supplier' => 'nullable|string|max:255',
            'product_name' => 'required|string|max:255',
            // P1: `bail` + the finite check (see PurchaseService::validateCards()): a JSON 1e400 is refused, not an HTTP 500
            'qty' => 'bail|required|integer|min:1',
            'cost' => ['bail', 'required', 'numeric', FiniteNumber::rule(), 'min:0'],
            'gst_percent' => ['bail', 'nullable', 'numeric', FiniteNumber::rule(), 'min:0', 'max:100'],
            'purchase_date' => 'required|date',
            'notes' => 'nullable|string|max:2000',
        ]);

        $card = [
            'mode' => PurchaseService::MODE_EXPENSE,
            'name' => $data['product_name'],
            'qty' => $data['qty'],
            'cost' => $data['cost'],
            'gst_percent' => $data['gst_percent'] ?? 0,
        ];

        if ($purchase) {
            $this->purchases->ensureItems($purchase);
            $items = $purchase->items()->get();
            if ($items->count() !== 1 || $items->first()->item_type !== PurchaseItem::TYPE_EXPENSE) {
                throw ValidationException::withMessages([
                    'product_name' => 'This purchase has several items or product items and must be edited with the multi-item form.',
                ]);
            }
            $card['id'] = $items->first()->id;
        }

        $header = ['supplier' => $data['supplier'] ?? null, 'purchase_date' => $data['purchase_date'], 'notes' => $data['notes'] ?? null];

        return [$header, [$card]];
    }

    private function headerData(Purchase $purchase): array
    {
        return [
            'id' => $purchase->id,
            'supplier' => $purchase->supplier,
            'purchase_date' => $purchase->purchase_date?->toDateString(),
            'notes' => $purchase->notes,
            'subtotal' => (float) $purchase->subtotal,
            'gst_amount' => (float) $purchase->gst_amount,
            'total' => (float) $purchase->total,
            'recorded_by' => $purchase->relationLoaded('recorder') ? $purchase->recorder?->only('id', 'name') : null,
            'created_at' => $purchase->created_at?->toDateTimeString(),
        ];
    }

    /** Fields the current single-item form reads; filled from the only expense line when there is exactly one. */
    private function legacyFormFields(Purchase $purchase): array
    {
        $items = $purchase->items()->get();
        $single = $items->count() === 1 && $items->first()->item_type === PurchaseItem::TYPE_EXPENSE ? $items->first() : null;

        return [
            'product_name' => $single?->item_name,
            'qty' => $single?->qty,
            'cost' => $single ? (float) $single->cost : null,
            'gst_percent' => $single ? (float) $single->gst_percent : 0,
        ];
    }

    /**
     * Items grouped into bill cards (one card per group_no). Missing products/variants are flagged, not fatal.
     * Archived products are loaded too (P3) and flagged `product_archived`; `product_deleted` means the product row
     * is really gone.
     */
    private function cards(Purchase $purchase): array
    {
        $items = $purchase->items()
            ->with([
                'product' => fn ($q) => $q->withTrashed()
                    ->select('id', 'name', 'type', 'sku', 'barcode', 'selling_price', 'cost_price', 'stock_qty', 'category_id', 'status', 'deleted_at',
                        'store_id', 'images'), // P5: for the Main Image thumbnail
                'product.category:id,name',
                'variant:id,product_id,sku,barcode,price,cost_price,stock_qty,attributes',
            ])
            ->get();

        return $items->groupBy('group_no')->map(function ($group) {
            $first = $group->first();
            $isProduct = $first->isProduct();
            $product = $first->product;

            return [
                'group_no' => $first->group_no,
                'id' => $first->id,
                'item_type' => $first->item_type,
                'mode' => $isProduct ? PurchaseService::MODE_SAVED_PRODUCT : PurchaseService::MODE_EXPENSE,
                'name' => $first->item_name,
                'gst_percent' => (float) $first->gst_percent,
                'product' => $product ? [
                    'id' => $product->id,
                    'name' => $product->name,
                    'type' => $product->type,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'selling_price' => $product->selling_price !== null ? (float) $product->selling_price : null,
                    'cost_price' => $product->cost_price !== null ? (float) $product->cost_price : null,
                    'stock_qty' => (int) $product->stock_qty,
                    'category' => $product->category?->name,
                    'status' => $product->status,
                    'image' => ProductImages::mainThumb($product), // P5: display only
                ] : null,
                'product_archived' => $isProduct && $product !== null && $product->trashed(),
                'product_deleted' => $isProduct && !$product,
                'lines' => $group->map(fn (PurchaseItem $item) => [
                    'id' => $item->id,
                    'variant_id' => $item->variant_id,
                    'variant_label' => $item->variant_label,
                    'variant' => $item->variant ? [
                        'sku' => $item->variant->sku,
                        'barcode' => $item->variant->barcode,
                        'selling_price' => (float) $item->variant->price,
                        'cost_price' => $item->variant->cost_price !== null ? (float) $item->variant->cost_price : null,
                        'stock_qty' => (int) $item->variant->stock_qty,
                    ] : null,
                    'variant_deleted' => $item->isVariantLine() && !$item->variant,
                    'qty' => $item->qty,
                    'cost' => (float) $item->cost,
                    'subtotal' => (float) $item->subtotal,
                    'gst_amount' => (float) $item->gst_amount,
                    'total' => (float) $item->total,
                    // What an existing-product line did to the product's prices (Phase 6a)
                    'price_changes' => in_array($item->item_type, [PurchaseItem::TYPE_EXISTING_SIMPLE, PurchaseItem::TYPE_EXISTING_VARIABLE], true) ? [
                        'previous_cost_price' => $item->previous_cost_price !== null ? (float) $item->previous_cost_price : null,
                        'cost_price_updated' => (bool) $item->cost_price_updated,
                        'previous_selling_price' => $item->previous_selling_price !== null ? (float) $item->previous_selling_price : null,
                        'new_selling_price' => $item->new_selling_price !== null ? (float) $item->new_selling_price : null,
                    ] : null,
                ])->values()->all(),
                'subtotal' => round((float) $group->sum('subtotal'), 2),
                'gst_amount' => round((float) $group->sum('gst_amount'), 2),
                'total' => round((float) $group->sum('total'), 2),
            ];
        })->values()->all();
    }

    /**
     * List row. Keeps the fields the current Index page reads (product_name, qty, cost, gst_percent)
     * by deriving them from the line items, plus summary fields for the upcoming list.
     */
    private function listRow(Purchase $p): array
    {
        $items = $p->items;
        // Product names can repeat, so product lines carry their SKU in the summary.
        $names = $items->map(fn (PurchaseItem $i) => $i->product?->sku ? "{$i->item_name} (SKU: {$i->product->sku})" : $i->item_name)
            ->unique()->values();
        $summary = $names->take(2)->implode(', ') . ($names->count() > 2 ? ' +' . ($names->count() - 2) : '');
        $single = $items->count() === 1 ? $items->first() : null;

        return [
            'id' => $p->id,
            'supplier' => $p->supplier,
            'purchase_date' => $p->purchase_date,
            'notes' => $p->notes,
            'subtotal' => $p->subtotal,
            'gst_amount' => $p->gst_amount,
            'total' => $p->total,
            'recorder' => $p->recorder?->only('id', 'name'),
            'items_count' => $items->pluck('group_no')->unique()->count(), // cards, not variant rows
            'items_summary' => $items->isEmpty() ? $p->product_name : $summary,
            'has_product_items' => $items->contains(fn (PurchaseItem $i) => $i->isProduct()),
            // Legacy display fields for the current list page.
            'product_name' => $items->isEmpty() ? $p->product_name : $summary,
            'qty' => $items->isEmpty() ? $p->qty : (int) $items->sum('qty'),
            'cost' => $items->isEmpty() ? $p->cost : ($single ? $single->cost : null),
            'gst_percent' => $items->isEmpty() ? $p->gst_percent : ($single ? $single->gst_percent : null),
        ];
    }
}
