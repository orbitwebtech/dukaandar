<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Customer;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseItem;
use App\Models\StockMovement;
use App\Models\Store;
use App\Services\SkuService;
use App\Services\StockService;
use App\Support\ProductImageFiles;
use App\Support\ProductImages;
use App\Support\ProductPriceLimits;
use App\Support\StockAdjustmentReasons;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProductController extends Controller
{
    /**
     * Variant validation errors are shown on the variant's own card, next to the field
     * (Products/Form.jsx), so messages name only the field: "The price field is required."
     * instead of "The variants.0.price field is required when variants is present."
     */
    private const VARIANT_FIELD_NAMES = [
        'sku' => 'SKU', 'barcode' => 'barcode', 'attributes' => 'attributes', 'price' => 'price',
        'cost_price' => 'cost', 'stock_qty' => 'stock', 'low_stock_threshold' => 'low stock alert',
    ];
    private const VARIANT_MESSAGES = [
        'variants.*.*.required_with' => 'The :attribute field is required.', // each * matches one key segment
    ];

    /** Purchase History (P4, D3): the newest bills listed on the product page; the total count is always sent. */
    private const PURCHASE_HISTORY_BILLS = 100;

    /** Order History (G4, D-G4-5): the newest orders listed on the product page; the total count is always sent. */
    private const ORDER_HISTORY_ORDERS = 100;

    public function __construct(private SkuService $skus, private StockService $stock)
    {
    }

    public function index(Request $request, Store $store)
    {
        // "Archived" is its own view (P3): only archived products, most recently archived first. Every other view
        // shows active and draft products only (the soft-delete scope leaves archived ones out).
        $archived = $request->input('status') === 'archived';
        $query = $archived
            ? $store->products()->onlyTrashed()->with('category', 'variants')
            : $store->products()->with('category', 'variants');

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        if (!$archived && ($status = $request->input('status'))) $query->where('status', $status);
        if ($categoryId = $request->input('category_id')) $query->where('category_id', $categoryId);

        $products = ($archived ? $query->orderByDesc('deleted_at')->orderByDesc('id') : $query->orderBy('created_at', 'desc'))
            ->paginate($request->input('per_page', 10))
            ->withQueryString()
            // P5: the Main Image's thumbnail (or original) URL for the list, null without images
            ->through(function (Product $product) {
                $product->setAttribute('main_image', ProductImages::mainThumb($product));

                return $product;
            });

        $categories = $store->categories()->orderBy('name')->get();

        return Inertia::render('Vendor/Products/Index', [
            'products' => $products,
            'categories' => $categories,
            'filters' => $request->only(['search', 'status', 'category_id']),
        ]);
    }

    public function create(Store $store)
    {
        $categories = $store->categories()->orderBy('name')->get();
        return Inertia::render('Vendor/Products/Form', ['categories' => $categories, 'limits' => ProductPriceLimits::forForm()]);
    }

    public function store(Request $request, Store $store)
    {
        // Price limits apply to the section that is saved: the form also sends the hidden one (a variable product's
        // selling_price, a simple product's variants), which is never saved - it keeps every check except the maximum.
        $type = $request->input('type');
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:100',
            'type' => 'required|in:simple,variable',
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('store_id', $store->id)], // this store's categories only
            'description' => 'nullable|string',
            'cost_price' => ProductPriceLimits::costRules('nullable', ProductPriceLimits::COST_PRICE_TOO_LARGE),
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'selling_price' => ProductPriceLimits::sellingRules('nullable', ProductPriceLimits::SELLING_PRICE_TOO_LARGE, $type === 'simple'), // any status
            'stock_qty' => 'nullable|integer|min:0',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'status' => 'required|in:active,draft',
            'variants' => 'nullable|array',
            'variants.*.attributes' => 'required_with:variants|array',
            'variants.*.price' => ProductPriceLimits::sellingRules('required_with:variants', ProductPriceLimits::VARIANT_PRICE_TOO_LARGE, $type === 'variable'),
            'variants.*.cost_price' => ProductPriceLimits::costRules('nullable', ProductPriceLimits::VARIANT_COST_TOO_LARGE, $type === 'variable'),
            'variants.*.stock_qty' => 'required_with:variants|integer|min:0',
            'variants.*.sku' => 'nullable|string',
            'variants.*.barcode' => 'nullable|string|max:100',
            'variants.*.low_stock_threshold' => 'nullable|integer|min:0',
            'variants.*.is_default' => 'nullable|boolean',
        ] + ProductImages::rules(), self::VARIANT_MESSAGES + ProductPriceLimits::productMessages() + ProductImages::messages(), $this->variantFieldNames($request));

        $hasInitialStock = ($validated['type'] === 'simple' && (int)($validated['stock_qty'] ?? 0) > 0)
            || ($validated['type'] === 'variable' && collect($validated['variants'] ?? [])->sum(fn ($v) => (int)$v['stock_qty']) > 0);

        // Images (P5): read, type-checked and cleaned of metadata BEFORE the transaction - nothing is decoded and
        // nothing of it runs under the store's SKU lock. The originals need the new product's id, so they are
        // written at the end of the transaction and removed again if it does not commit; thumbnails after the commit.
        $newImages = ProductImages::prepare((array) $request->file('new_images', []));
        $written = [];
        $productId = null;

        // SKU: unique in the store across products and variants, checked under the store's SKU lock.
        $this->transactionWithImages(function () use ($store, $validated, $hasInitialStock, $newImages, &$written, &$productId) {
            $this->skus->lockStore($store);
            $variantSkus = $validated['type'] === 'variable' ? $this->variantSkus($validated['variants'] ?? []) : [];
            $sku = SkuService::clean($validated['sku'] ?? null);
            $this->assertSkusAvailable($store, $sku, $variantSkus, null);
            $sku ??= $this->skus->generate($store, array_filter($variantSkus));

            $product = $store->products()->create([
                'name' => $validated['name'],
                'sku' => $sku,
                'barcode' => $validated['barcode'] ?: null,
                'type' => $validated['type'],
                'category_id' => $validated['category_id'],
                'description' => $validated['description'] ?? null,
                'cost_price' => $validated['cost_price'] ?? null,
                'tax_rate' => $validated['tax_rate'] ?? 0,
                'selling_price' => $validated['type'] === 'simple' ? ($validated['selling_price'] ?? null) : null,
                'stock_qty' => $validated['type'] === 'simple' ? ($validated['stock_qty'] ?? 0) : 0,
                'low_stock_threshold' => $validated['type'] === 'simple' ? ($validated['low_stock_threshold'] ?? null) : null,
                'status' => $validated['status'],
                'last_restocked_at' => $hasInitialStock ? now() : null,
            ]);
            // Stock history: a simple product created with stock (a variable product's own stock is always 0)
            $this->stock->record($product, 0, (int) $product->stock_qty, StockService::INITIAL_STOCK);

            if ($validated['type'] === 'variable' && !empty($validated['variants'])) {
                foreach ($validated['variants'] as $i => $v) {
                    $variant = ProductVariant::create([
                        'product_id' => $product->id,
                        'store_id' => $store->id,
                        'sku' => $variantSkus[$i] ?? null,
                        'barcode' => $v['barcode'] ?? null,
                        'attributes' => $this->normalizeAttributes($v['attributes']),
                        'price' => $v['price'],
                        'cost_price' => $v['cost_price'] ?? null,
                        'stock_qty' => $v['stock_qty'],
                        'low_stock_threshold' => $v['low_stock_threshold'] ?? null,
                        'is_default' => $v['is_default'] ?? false,
                    ]);
                    $this->stock->record($variant, 0, (int) $variant->stock_qty, StockService::INITIAL_STOCK);
                }
            }

            // P5: originals into products/{store}/{product}/, Main Image first (the form's order)
            $productId = $product->id;
            if ($newImages) {
                $paths = ProductImages::store($store->id, $product->id, $newImages, $written);
                $product->update(['images' => ProductImages::apply(null, [], (array) ($validated['image_order'] ?? []), $paths)['images']]);
                $orientations = array_column($newImages, 'orientation');
                DB::afterCommit(fn () => ProductImages::afterCommit($store->id, $product->id, [], $paths, $orientations));
            }
        }, $written, function () use ($store, &$productId) {
            return $productId !== null ? [$store->id, $productId] : null; // a product that never committed: its folder goes too
        });

        return redirect()->route('products.index')->with('success', 'Product created successfully.');
    }

    /**
     * P5: runs a product save in a transaction. If it does not commit, the image files it wrote ($written, filled
     * while it runs) are removed again - and, for a new product that never existed, its folder. Files of saved
     * images are only ever removed by after-commit callbacks, so a failed save never loses an existing image.
     */
    private function transactionWithImages(callable $work, array &$written, ?callable $newProductFolder = null): void
    {
        $committed = false;
        try {
            DB::transaction(function () use ($work, &$committed) {
                DB::afterCommit(function () use (&$committed) {
                    $committed = true;
                });
                $work();
            });
        } catch (Throwable $e) {
            if (!$committed) {
                ProductImages::discard($written, $newProductFolder ? $newProductFolder() : null);
            }
            throw $e;
        }
    }

    public function show(Request $request, Store $store, Product $product)
    {
        // G4: the product no longer carries its order lines (they brought full order and customer records to every
        // products.read user) - the Order History is its own prop below
        $product->load('category', 'variants');
        // P4: supplier and purchase-cost data only for users who may read purchases - decided here, on the server
        $canReadPurchases = $request->user()->hasPermission($store, 'purchases.read');
        // M9: the product's and its variants' cost price go out only to users who may read purchases (hidden by default)
        if ($canReadPurchases) {
            $product->makeVisible('cost_price');
            $product->variants->each->makeVisible('cost_price');
        }
        // G4 (D-G4-1, D-G4-2): the Order History only for users who may read orders; customer names only with customers.read
        $canReadOrders = $request->user()->hasPermission($store, 'orders.read');
        $canReadCustomers = $request->user()->hasPermission($store, 'customers.read');

        return Inertia::render('Vendor/Products/Show', [
            'product' => $product,
            // P3: archived products have a read-only page (banner with Restore / Delete permanently)
            'archived' => $product->trashed(),
            // Stock history (P2): newest first, 20 per page (?movements_page=N); a closure, so a partial reload of
            // just this prop (the history's own paging) does not need the rest of the page.
            'movements' => fn () => $this->stockMovementsPage($store, $product),
            'adjustmentReasons' => StockAdjustmentReasons::forForm(),
            // Purchase history (P4): null without purchases.read. A closure: built on a full page load only, never on
            // the stock history's partial reloads.
            'purchaseHistory' => $canReadPurchases ? fn () => $this->purchaseHistory($store, $product) : null,
            // Order History (G4): null without orders.read (nothing is queried). A closure: built on a full page load
            // only, never on the stock history's partial reloads.
            'orderHistory' => $canReadOrders ? fn () => $this->orderHistory($store, $product, $canReadCustomers) : null,
            // Images (P5): the gallery, Main Image first; a closure like the props above (not rebuilt on partial reloads)
            'gallery' => fn () => ProductImages::present($product),
        ]);
    }

    /**
     * Purchase History (P4, decisions D1-D3): the bills that bought this product - newest bill date first, then the
     * highest bill number - at most PURCHASE_HISTORY_BILLS of them, each with every line of this product on it and
     * the variant label stored on the line when the bill was saved (D2), plus the total number of such bills.
     * A bill's number is its id ("Purchase #id", as in the stock history). Read-only: three plain SELECTs, no locks,
     * nothing written (PurchaseService::ensureItems() is deliberately not used). The lines and their bills must both
     * belong to this store; expense lines never match (Product::purchaseItems()).
     */
    private function purchaseHistory(Store $store, Product $product): array
    {
        $matching = fn () => $product->purchaseItems()->toBase()
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchase_items.store_id', $store->id)
            ->where('purchases.store_id', $store->id);

        $total = $matching()->distinct()->count('purchase_items.purchase_id');
        $bills = $matching()->distinct()
            ->select('purchases.id', 'purchases.purchase_date', 'purchases.supplier')
            ->orderByDesc('purchases.purchase_date')->orderByDesc('purchases.id')
            ->limit(self::PURCHASE_HISTORY_BILLS)
            ->get();

        $lines = $bills->isEmpty() ? collect() : $product->purchaseItems()
            ->where('purchase_items.store_id', $store->id)
            ->whereIn('purchase_items.purchase_id', $bills->pluck('id'))
            ->orderBy('purchase_items.group_no')->orderBy('purchase_items.sort_order')->orderBy('purchase_items.id')
            ->get(['purchase_items.id', 'purchase_items.purchase_id', 'purchase_items.item_type', 'purchase_items.variant_label',
                'purchase_items.qty', 'purchase_items.cost', 'purchase_items.gst_percent', 'purchase_items.total'])
            ->groupBy(fn (PurchaseItem $line) => (int) $line->purchase_id);

        $created = [PurchaseItem::TYPE_NEW_SIMPLE, PurchaseItem::TYPE_NEW_VARIABLE];

        return [
            'total_bills' => $total,
            'limit' => self::PURCHASE_HISTORY_BILLS,
            'bills' => $bills->map(fn ($bill) => [
                'id' => (int) $bill->id,
                'number' => (int) $bill->id,
                'purchase_date' => substr((string) $bill->purchase_date, 0, 10),
                'supplier' => trim((string) $bill->supplier) === '' ? null : trim((string) $bill->supplier),
                'lines' => ($lines->get((int) $bill->id) ?? collect())->map(fn (PurchaseItem $line) => [
                    'id' => $line->id,
                    'type' => in_array($line->item_type, $created, true) ? 'created' : 'restock',
                    'variant_label' => $line->variant_label,
                    'qty' => (int) $line->qty,
                    'cost' => (float) $line->cost,
                    'gst_percent' => (float) $line->gst_percent,
                    'total' => (float) $line->total,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** One page of a product's stock history, in the shape the Stock History card shows (snapshots, no ids of other stores). */
    /**
     * Order History (G4, decisions D-G4-1..7): the orders that contain this product - order date newest first, then
     * the highest id - at most ORDER_HISTORY_ORDERS of them, plus the total number of such orders. One row per order
     * (all its lines of this product summed: qty, line totals, variant labels), every status, with only the order's
     * id, number, date and status - and the customer's name only when $withCustomers (customers.read); no other
     * order or customer field is ever read. An order line counts only when the line AND its order both belong to this
     * store (D-G4-7); customer names are looked up in this store only (deleted customers included, D-G4-3).
     * Read-only: plain SELECTs, no locks, nothing written. Only called for users with orders.read (show()).
     */
    private function orderHistory(Store $store, Product $product, bool $withCustomers): array
    {
        $matching = fn () => DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at') // Orders audit M4: deleted orders are not listed (approved one-line change)
            ->where('order_items.product_id', $product->id)
            ->where('order_items.store_id', $store->id)
            ->where('orders.store_id', $store->id);

        $total = $matching()->distinct()->count('order_items.order_id');
        $orders = $matching()->distinct()
            ->select('orders.id', 'orders.order_number', 'orders.order_date', 'orders.status', 'orders.customer_id')
            ->orderByDesc('orders.order_date')->orderByDesc('orders.id')
            ->limit(self::ORDER_HISTORY_ORDERS)
            ->get();

        $lines = $orders->isEmpty() ? collect() : $matching()
            ->whereIn('order_items.order_id', $orders->pluck('id'))
            ->orderBy('order_items.id')
            ->get(['order_items.order_id', 'order_items.variant_id', 'order_items.qty', 'order_items.unit_price', 'order_items.line_total'])
            ->groupBy(fn ($line) => (int) $line->order_id);

        $variantIds = $lines->flatten(1)->pluck('variant_id')->filter()->unique()->values();
        $labels = $variantIds->isEmpty() ? collect() : ProductVariant::where('product_id', $product->id)->whereIn('id', $variantIds)
            ->get(['id', 'attributes'])
            ->mapWithKeys(fn (ProductVariant $variant) => [$variant->id => $variant->getAttributeLabel()]);

        $names = $withCustomers && $orders->isNotEmpty()
            ? Customer::withTrashed()->where('store_id', $store->id)->whereIn('id', $orders->pluck('customer_id')->filter()->unique()->values())->pluck('name', 'id')
            : collect();

        return [
            'total_orders' => $total,
            'limit' => self::ORDER_HISTORY_ORDERS,
            'show_customers' => $withCustomers,
            'orders' => $orders->map(function ($order) use ($lines, $labels, $names, $withCustomers) {
                $own = $lines->get((int) $order->id) ?? collect();

                return [
                    'id' => (int) $order->id,
                    'order_number' => $order->order_number,
                    'order_date' => substr((string) $order->order_date, 0, 10),
                    'status' => $order->status,
                ] + ($withCustomers ? ['customer_name' => $names->get($order->customer_id)] : []) + [
                    'qty' => (int) $own->sum('qty'),
                    'total' => round($own->sum(fn ($line) => $line->line_total !== null ? (float) $line->line_total : (float) $line->unit_price * (int) $line->qty), 2),
                    'variants' => $own->map(fn ($line) => $line->variant_id ? (string) $labels->get($line->variant_id, '') : '')
                        ->filter(fn ($label) => $label !== '')->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    private function stockMovementsPage(Store $store, Product $product)
    {
        return $product->stockMovements()
            ->where('store_id', $store->id)
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'movements_page')
            ->withQueryString()
            ->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'created_at' => $m->created_at?->toIso8601String(),
                'type' => $m->type,
                'variant_id' => $m->variant_id,
                'variant_label' => $m->variant_label,
                'variant_deleted' => $m->variant_id === null && $m->variant_label !== null,
                'quantity_change' => $m->quantity_change,
                'balance_after' => $m->balance_after,
                'reason' => $m->reason,
                'reason_label' => StockAdjustmentReasons::label($m->reason),
                'note' => $m->note,
                'order_id' => $m->order_id,
                'purchase_id' => $m->purchase_id,
                'reference_label' => $m->reference_label,
                'user_name' => $m->user_name,
            ]);
    }

    public function edit(Store $store, Product $product)
    {
        $product->load('variants');
        // M9: the edit form (products.update) shows and saves the cost price - hidden everywhere else by default
        $product->makeVisible('cost_price');
        $product->variants->each->makeVisible('cost_price');
        $categories = $store->categories()->orderBy('name')->get();
        return Inertia::render('Vendor/Products/Form', [
            'product' => $product,
            'categories' => $categories,
            'productImages' => ProductImages::present($product), // P5: saved images, Main Image first
            'limits' => ProductPriceLimits::forForm(),
        ]);
    }

    public function update(Request $request, Store $store, Product $product)
    {
        // Stock can already be below zero (purchases allow it). The typed stock only has to be at least
        // min(0, stock shown when the form opened): unchanged negative stock - or raising it - passes,
        // so details can be saved; a new or lower negative value can't be typed. >= 0 stock: min:0, as before.
        $stockFloor = fn ($loaded) => is_numeric($loaded) ? min(0, (int) $loaded) : 0;
        $variantStockRules = [];
        foreach ((array) $request->input('variants', []) as $i => $v) {
            $variantStockRules["variants.$i.stock_qty"] = ['required_with:variants', 'integer', 'min:' . $stockFloor(is_array($v) ? ($v['stock_qty_original'] ?? null) : null)];
        }

        // Price limits apply to the section that is saved (see store()): the hidden one keeps every check except the maximum.
        $type = $request->input('type');
        $validated = $request->validate($variantStockRules + [
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:100',
            'type' => 'required|in:simple,variable',
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('store_id', $store->id)], // this store's categories only
            'description' => 'nullable|string',
            'cost_price' => ProductPriceLimits::costRules('nullable', ProductPriceLimits::COST_PRICE_TOO_LARGE),
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'selling_price' => ProductPriceLimits::sellingRules('nullable', ProductPriceLimits::SELLING_PRICE_TOO_LARGE, $type === 'simple'), // any status
            'stock_qty' => 'nullable|integer|min:' . $stockFloor($request->input('stock_qty_original')),
            'stock_qty_original' => 'nullable|integer', // stock shown when the form was opened (see applyStockEdit)
            'low_stock_threshold' => 'nullable|integer|min:0',
            'status' => 'required|in:active,draft',
            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|integer',
            'variants.*.attributes' => 'required_with:variants|array',
            'variants.*.price' => ProductPriceLimits::sellingRules('required_with:variants', ProductPriceLimits::VARIANT_PRICE_TOO_LARGE, $type === 'variable'), // existing and new variants
            'variants.*.cost_price' => ProductPriceLimits::costRules('nullable', ProductPriceLimits::VARIANT_COST_TOO_LARGE, $type === 'variable'),
            // variants.N.stock_qty: per-variant floor, see $variantStockRules above
            'variants.*.stock_qty_original' => 'nullable|integer',
            'variants.*.sku' => 'nullable|string',
            'variants.*.barcode' => 'nullable|string|max:100',
            'variants.*.low_stock_threshold' => 'nullable|integer|min:0',
            'variants.*.is_default' => 'nullable|boolean',
        ] + ProductImages::rules(), [
            'stock_qty.min' => 'Stock can\'t be set below :min.',
            'variants.*.stock_qty.min' => 'Stock can\'t be set below :min.',
        ] + self::VARIANT_MESSAGES + ProductPriceLimits::productMessages() + ProductImages::messages(), $this->variantFieldNames($request));

        // Images (P5, decision 9): only when the form sent image fields - otherwise `images` is not touched at all.
        // New files are read and cleaned of metadata here (no decoding); removals and the order are applied to the
        // LOCKED row's list below, so a stale form can't delete images someone else added meanwhile.
        $imageEdit = ProductImages::requested($request);
        $newImages = $imageEdit ? ProductImages::prepare((array) $request->file('new_images', [])) : [];
        $removedImages = (array) ($validated['removed_images'] ?? []);
        $imageOrder = (array) ($validated['image_order'] ?? []);
        if ($newImages) { // early check against the saved list, before any file is written (the locked re-check is the authority)
            ProductImages::apply($product->images, $removedImages, $imageOrder, array_map(fn ($i) => "\0new$i", array_keys($newImages)));
        }
        $written = [];
        $newPaths = [];

        $this->transactionWithImages(function () use ($store, $product, $validated, $imageEdit, $newImages, $removedImages, $imageOrder, &$written, &$newPaths) {
            // P5: new originals first - before any lock is taken, so nothing waits while files are written
            $newPaths = ProductImages::store($store->id, $product->id, $newImages, $written);
            // SKU: unique in the store across products and variants, checked under the store's SKU lock.
            // The product keeps its own SKU when the field is left blank (as before); its own SKU and its
            // variants' SKUs don't count as conflicts because this request replaces them.
            $this->skus->lockStore($store);
            // The product row before any of its variants (Issue #5): the lock order every stock flow uses
            // (orders, purchases, Adjust Stock), so a product edit and an order can't deadlock on them.
            $locked = Product::whereKey($product->id)->lockForUpdate()->first();
            // P5: the new image list from the locked row (the count limit is re-checked here, on the current list)
            $imageChange = $imageEdit ? ProductImages::apply(($locked ?? $product)->images, $removedImages, $imageOrder, $newPaths) : null;
            // Before anything is written: refuse to delete variants that carry history or stock,
            // and refuse a Simple -> Variable conversion that would lose history or stock.
            $this->assertVariantsDeletable($product, $validated);
            $converting = $validated['type'] === 'variable' && $product->getOriginal('type') === 'simple';
            if ($converting) {
                $this->assertConvertibleToVariable($product, $validated);
            }
            $variantSkus = $validated['type'] === 'variable' ? $this->variantSkus($validated['variants'] ?? []) : [];
            $sku = SkuService::clean($validated['sku'] ?? null) ?? SkuService::clean($product->sku);
            $this->assertSkusAvailable($store, $sku, $variantSkus, $product->id);
            $sku ??= $this->skus->generate($store, array_filter($variantSkus));

            $stockIncreased = false;

            // Product details only: stock is never written from the form's (possibly stale) value.
            // Switching a simple product to variable still zeroes the parent stock, as before.
            $product->update([
                'name' => $validated['name'],
                'sku' => $sku,
                'barcode' => $validated['barcode'] ?: null,
                'type' => $validated['type'],
                'category_id' => $validated['category_id'],
                'description' => $validated['description'] ?? null,
                'cost_price' => $validated['cost_price'] ?? null,
                'tax_rate' => $validated['tax_rate'] ?? 0,
                // A (safe) Simple -> Variable conversion keeps the product's saved selling price and threshold;
                // other variable saves clear them, as before.
                'selling_price' => $validated['type'] === 'simple' ? ($validated['selling_price'] ?? null)
                    : ($converting ? $product->getOriginal('selling_price') : null),
                'low_stock_threshold' => $validated['type'] === 'simple' ? ($validated['low_stock_threshold'] ?? null)
                    : ($converting ? $product->getOriginal('low_stock_threshold') : null),
                'status' => $validated['status'],
            ] + ($converting ? ['stock_qty' => 0] : []) // a conversion is only allowed at 0 stock (assertConvertibleToVariable)
              + ($imageChange !== null ? ['images' => $imageChange['images']] : [])); // P5: Main Image first; [] when all were removed
            if ($imageChange !== null) {
                // P5: removed files (originals + thumbnails, own folder only) go after the commit, never before
                $orientations = array_column($newImages, 'orientation');
                DB::afterCommit(fn () => ProductImages::afterCommit($store->id, $product->id, $imageChange['removed'], $newPaths, $orientations));
            }

            if ($validated['type'] === 'simple') {
                $stockIncreased = $this->applyStockEdit(
                    Product::class, $product->id, (int) ($validated['stock_qty'] ?? 0), $validated['stock_qty_original'] ?? null
                ) > 0;
            }

            if ($validated['type'] === 'variable') {
                $existingIds = collect($validated['variants'] ?? [])->pluck('id')->filter()->toArray();
                $product->variants()->whereNotIn('id', $existingIds)->delete();
                // Every remaining variant gets its SKU from this request; clear them first so swapping
                // SKUs between this product's variants can't trip the unique index part-way through.
                $product->variants()->update(['sku' => null]);

                foreach ($validated['variants'] ?? [] as $i => $v) {
                    if (!empty($v['id'])) {
                        $existing = ProductVariant::where('id', $v['id'])->where('product_id', $product->id)->first();
                        if ($existing) {
                            // Variant details only; its stock changes by the user's edit, never by the stale value.
                            // Low-stock threshold: saved value kept unless the form sent one (an empty field = null,
                            // i.e. the user cleared it on purpose); a request without it never wipes it.
                            $existing->update([
                                'sku' => $variantSkus[$i] ?? null,
                                'barcode' => $v['barcode'] ?? null,
                                'attributes' => $this->normalizeAttributes($v['attributes']),
                                'price' => $v['price'],
                                'cost_price' => $v['cost_price'] ?? null,
                                'is_default' => $v['is_default'] ?? false,
                            ] + (array_key_exists('low_stock_threshold', $v) ? ['low_stock_threshold' => $v['low_stock_threshold']] : []));
                            if ($this->applyStockEdit(ProductVariant::class, $existing->id, (int) $v['stock_qty'], $v['stock_qty_original'] ?? null) > 0) {
                                $stockIncreased = true;
                            }
                        }
                    } else {
                        if ((int)$v['stock_qty'] > 0) $stockIncreased = true;
                        $variant = ProductVariant::create([
                            'product_id' => $product->id,
                            'store_id' => $store->id,
                            'sku' => $variantSkus[$i] ?? null,
                            'barcode' => $v['barcode'] ?? null,
                            'attributes' => $this->normalizeAttributes($v['attributes']),
                            'price' => $v['price'],
                            'cost_price' => $v['cost_price'] ?? null,
                            'stock_qty' => $v['stock_qty'],
                            'low_stock_threshold' => $v['low_stock_threshold'] ?? null,
                            'is_default' => $v['is_default'] ?? false,
                        ]);
                        $this->stock->record($variant, 0, (int) $variant->stock_qty, StockService::INITIAL_STOCK);
                    }
                }
            } else {
                $product->variants()->delete();
            }

            if ($stockIncreased) {
                $product->update(['last_restocked_at' => now()]);
            }
        }, $written);

        return redirect()->route('products.index')->with('success', 'Product updated successfully.');
    }

    public function duplicate(Store $store, Product $product)
    {
        $product->load('variants');

        // The copy gets a new, unique generated SKU (its variants start without SKUs, as before).
        $copy = DB::transaction(function () use ($store, $product) {
            $this->skus->lockStore($store);
            $copy = $store->products()->create([
                'name' => $product->name . ' (Copy)',
                'sku' => $this->skus->generate($store),
                'barcode' => null,
                'type' => $product->type,
                'category_id' => $product->category_id,
                'description' => $product->description,
                'cost_price' => $product->cost_price,
                'tax_rate' => $product->tax_rate,
                'selling_price' => $product->selling_price,
                'stock_qty' => 0,
                'low_stock_threshold' => $product->low_stock_threshold,
                'status' => 'draft',
            ]);

            foreach ($product->variants as $v) {
                ProductVariant::create([
                    'product_id' => $copy->id,
                    'store_id' => $store->id,
                    'sku' => null,
                    'barcode' => null,
                    'attributes' => $v->attributes,
                    'price' => $v->price,
                    'cost_price' => $v->cost_price,
                    'stock_qty' => 0,
                    'low_stock_threshold' => $v->low_stock_threshold,
                    'is_default' => $v->is_default,
                ]);
            }

            return $copy;
        });

        return redirect()->route('products.edit', $copy)->with('success', 'Product duplicated as draft. Adjust and save to publish.');
    }

    /**
     * Delete = ARCHIVE, always (D4). The product is soft-deleted: it leaves product lists, pickers, the scanner and
     * stock reports, while its row, status, variants, stock, SKUs, images, stock history and every order / purchase
     * link stay exactly as they are (one UPDATE of deleted_at; stock is never written here). It can be restored
     * (restore, D5) or, as a separate action, deleted permanently (forceDestroy, C4).
     */
    public function destroy(Store $store, Product $product)
    {
        $product->delete();

        return redirect()->route('products.index')->with('success',
            "Product archived. \"{$product->name}\" is hidden from product lists and pickers; its stock, variants, stock history, "
            . 'past orders and purchases are kept. You can restore it from the Archived view.');
    }

    /**
     * Restore an archived product (D5; the route needs products.delete). Only the archive mark is cleared, so its
     * status (active or draft), variants, stock, SKUs, images and stock history are exactly as they were.
     * The row is locked and re-read inside the transaction, so a permanent delete or restore that just happened is
     * seen. If another product now uses one of its SKUs (possible only with data older than the SKU rules: archived
     * SKUs stay reserved), it stays archived with a clear message - a restore never leaves two products with one SKU
     * and never changes another product.
     */
    public function restore(Store $store, Product $product)
    {
        [$state, $name] = DB::transaction(function () use ($store, $product) {
            $locked = Product::withTrashed()->where('store_id', $store->id)->whereKey($product->id)->lockForUpdate()->first();
            if (!$locked) {
                return ['gone', $product->name];
            }
            if (!$locked->trashed()) {
                return ['active', $locked->name];
            }

            $codes = array_values(array_filter(array_merge([$locked->sku], $locked->variants()->pluck('sku')->all())));
            $taken = $this->skus->taken($store, $codes, $locked->id);
            if ($taken) {
                $conflicts = collect($codes)
                    ->filter(fn ($code) => isset($taken[SkuService::key($code)]))
                    ->map(fn ($code) => "SKU \"{$code}\" is now used by {$taken[SkuService::key($code)]}")
                    ->unique()->implode('; ');
                throw ValidationException::withMessages(['restore' =>
                    "\"{$locked->name}\" was not restored: {$conflicts}. Give that product another SKU first, then restore this one."]);
            }

            $locked->restore();

            return [$locked->status === 'draft' ? 'restored_draft' : 'restored_active', $locked->name];
        }, 3);

        if ($state === 'gone') {
            return redirect()->route('products.index', ['status' => 'archived'])
                ->with('error', "\"{$name}\" no longer exists: it was deleted permanently.");
        }
        if ($state === 'active') {
            return back()->with('error', "\"{$name}\" is not archived, so there is nothing to restore.");
        }

        return back()->with('success', "\"{$name}\" restored " . ($state === 'restored_draft' ? 'as a draft' : 'as active')
            . '. Its stock, variants and stock history are unchanged.');
    }

    /**
     * Permanent delete (D4 / D9 / C4; the route needs products.delete). Only for an ARCHIVED product with no stock -
     * on the product row or on any variant - that never appeared in an order (any status: order_items.product_id is
     * ON DELETE CASCADE, so its lines would vanish from past orders) or on a purchase bill.
     * Every check runs inside the transaction after the product row is locked (then its variants: the usual lock
     * order), on fresh locked reads of the stock. Whatever the page showed, a stock change, order or purchase committed
     * meanwhile is seen, and one still in flight has to wait (an order line insert locks the product row for its
     * foreign key). A refusal changes nothing.
     * Then the ledger rows are deleted (D9; stock_movements.product_id is ON DELETE CASCADE as a backstop), the product
     * row goes and its variants with it (FK cascade), and its image files are removed only after the commit.
     */
    public function forceDestroy(Store $store, Product $product)
    {
        $done = DB::transaction(function () use ($store, $product) {
            $locked = Product::withTrashed()->where('store_id', $store->id)->whereKey($product->id)->lockForUpdate()->first();
            if (!$locked) {
                return null; // deleted permanently a moment ago (e.g. a second click)
            }
            if (!$locked->trashed()) {
                throw ValidationException::withMessages(['permanent_delete' =>
                    "Only archived products can be deleted permanently. Archive \"{$locked->name}\" first."]);
            }

            $variants = $locked->variants()->orderBy('id')->lockForUpdate()->get();
            $problems = [];
            if ((int) $locked->stock_qty !== 0) {
                $problems[] = "it still has stock ({$locked->stock_qty})";
            }
            $stocked = $variants->filter(fn (ProductVariant $v) => (int) $v->stock_qty !== 0)
                ->map(fn (ProductVariant $v) => ($v->getAttributeLabel() ?: ($v->sku ?: "variant #{$v->id}")) . " = {$v->stock_qty}");
            if ($stocked->isNotEmpty()) {
                $problems[] = 'its variants still have stock (' . $stocked->implode(', ') . ')';
            }
            $orders = OrderItem::where('product_id', $locked->id)->distinct()->count('order_id');
            if ($orders > 0) {
                $problems[] = "it appears in {$orders} " . ($orders === 1 ? 'order' : 'orders');
            }
            $bills = PurchaseItem::where('product_id', $locked->id)->distinct()->count('purchase_id');
            if ($bills > 0) {
                $problems[] = "it appears on {$bills} purchase " . ($bills === 1 ? 'bill' : 'bills');
            }
            if ($problems) {
                $help = ($orders > 0 || $bills > 0)
                    ? ' A product used in orders or purchases stays archived, so those records stay complete.'
                    : ' Bring the stock to 0 first: restore it, adjust the stock to 0, then archive it again.';
                throw ValidationException::withMessages(['permanent_delete' =>
                    "\"{$locked->name}\" can't be deleted permanently: " . implode('; ', $problems) . '.' . $help]);
            }

            $ledgerRows = StockMovement::where('product_id', $locked->id)->delete(); // D9
            [$storeId, $productId, $images] = [(int) $locked->store_id, (int) $locked->id, $locked->images];
            $locked->forceDelete(); // variants go with it: product_variants.product_id is ON DELETE CASCADE

            // The files go only once the delete is final: this runs after COMMIT and is dropped on a rollback.
            DB::afterCommit(fn () => ProductImageFiles::deleteForProduct($storeId, $productId, $images));

            return ['name' => $locked->name, 'variants' => $variants->count(), 'ledger_rows' => $ledgerRows];
        }, 3);

        if ($done === null) {
            return redirect()->route('products.index', ['status' => 'archived'])
                ->with('error', "\"{$product->name}\" was already deleted permanently.");
        }

        $with = $done['variants'] > 0
            ? "its {$done['variants']} " . ($done['variants'] === 1 ? 'variant' : 'variants') . ' and its stock history'
            : 'its stock history';

        return redirect()->route('products.index', ['status' => 'archived'])
            ->with('success', "\"{$done['name']}\" was deleted permanently, with {$with}.");
    }

    /**
     * Adjust Stock (approved decisions D6 / D7 / D8): increase or decrease a simple product's stock, or one variant's,
     * by a quantity (1 - 1,000,000) with a preset reason for that direction; "Other" needs a note. A decrease larger
     * than the current stock is refused (never clamped), so negative or zero stock can only go up; an increase adds
     * exactly the quantity. A variable product's own stock is never adjusted: a variant must be chosen.
     * The change is recorded in the stock history (manual_increase / manual_decrease, with reason, note and user).
     */
    public function adjustStock(Request $request, Store $store, Product $product)
    {
        $validated = $request->validate([
            'variant_id' => 'nullable|integer|exists:product_variants,id',
            'direction' => 'required|in:increase,decrease',
            'quantity' => 'required|integer|min:1|max:1000000',
            'reason' => ['required', 'string', Rule::in(StockAdjustmentReasons::keysFor($request->input('direction')))],
            'note' => ['nullable', 'string', 'max:500', Rule::requiredIf($request->input('reason') === StockAdjustmentReasons::OTHER)],
        ], [
            'direction.required' => 'Choose whether to increase or decrease the stock.',
            'quantity.required' => 'Enter how many units to add or remove.',
            'quantity.integer' => 'The quantity must be a whole number.',
            'quantity.min' => 'The quantity must be at least 1.',
            'quantity.max' => 'The quantity can be at most 1,000,000.',
            'reason.required' => 'Choose a reason.',
            'reason.in' => 'Choose a reason from the list.',
            'note.required' => 'Add a note when the reason is Other.',
            'note.max' => 'The note can be at most 500 characters.',
        ]);
        if ($product->type === 'variable' && empty($validated['variant_id'])) {
            throw ValidationException::withMessages(['variant_id' => 'Choose which variant to adjust.']);
        }

        $increase = $validated['direction'] === 'increase';
        $quantity = (int) $validated['quantity'];

        // Issue #5: one transaction; the product row is locked, then the variant row (the lock order every stock
        // flow uses), and the new stock is computed from the locked values, so a sale, purchase or adjustment
        // saved meanwhile is never overwritten. A refusal below rolls back with nothing written.
        DB::transaction(function () use ($product, $validated, $increase, $quantity) {
            $locked = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $row = $validated['variant_id']
                ? $locked->variants()->where('id', $validated['variant_id'])->lockForUpdate()->firstOrFail()
                : $locked;

            $before = (int) $row->stock_qty;
            if (!$increase && $quantity > $before) { // D6: refused, never clamped
                throw ValidationException::withMessages(['quantity' => $before <= 0
                    ? "There is no stock to remove (current stock: {$before})."
                    : "Only {$before} in stock - you can't remove {$quantity}."]);
            }
            $after = $increase ? $before + $quantity : $before - $quantity;
            if ($after > 2147483647) {
                throw ValidationException::withMessages(['quantity' => 'That would take the stock above the maximum (2,147,483,647).']);
            }

            $row->stock_qty = $after;
            if ($row === $locked && $increase) {
                $locked->last_restocked_at = now(); // a restock is recorded (as before)
            }
            $row->save();
            $this->stock->record($row, $before, $after, $increase ? StockService::MANUAL_INCREASE : StockService::MANUAL_DECREASE,
                ['reason' => $validated['reason'], 'note' => $validated['note'] ?? null]);

            if ($row !== $locked && $increase) {
                $locked->last_restocked_at = now(); // a variant restock is recorded on its product (as before)
                $locked->save();
            }
        }, 3);

        return back()->with('success', 'Stock adjusted.');
    }

    public function showImport(Store $store)
    {
        return Inertia::render('Vendor/Products/Import');
    }

    public function lookup(Request $request, Store $store)
    {
        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return response()->json(['found' => false, 'message' => 'Empty code']);
        }

        // 1. Try variant by sku/barcode first (gives us a precise pick)
        $variant = ProductVariant::where('store_id', $store->id)
            ->where(function ($q) use ($code) {
                $q->where('sku', $code)->orWhere('barcode', $code);
            })
            ->with('product:id,name,type,status,selling_price')
            ->first();

        if ($variant && $variant->product && $variant->product->status === 'active') {
            return response()->json([
                'found' => true,
                'product_id' => $variant->product_id,
                'product_name' => $variant->product->name,
                'variant_id' => $variant->id,
                'variant_label' => $variant->getAttributeLabel(),
                'price' => (float) $variant->price,
                'stock' => (int) $variant->stock_qty,
            ]);
        }

        // 2. Try product by sku/barcode
        $product = $store->products()
            ->where(function ($q) use ($code) {
                $q->where('sku', $code)->orWhere('barcode', $code);
            })
            ->where('status', 'active')
            ->first();

        if (!$product) {
            return response()->json(['found' => false, 'message' => "No active product with code {$code}"]);
        }

        if ($product->type === 'variable') {
            return response()->json([
                'found' => false,
                'message' => "{$product->name} is a variable product. Scan a specific variant's barcode instead.",
            ]);
        }

        return response()->json([
            'found' => true,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'variant_id' => null,
            'variant_label' => null,
            'price' => (float) $product->selling_price,
            'stock' => (int) $product->stock_qty,
        ]);
    }

    public function sampleCsv(Store $store): StreamedResponse
    {
        $headers = [
            'type', 'name', 'sku', 'barcode', 'category', 'description',
            'cost_price', 'selling_price', 'tax_rate', 'stock_qty', 'low_stock_threshold', 'status',
            'variant_attributes', 'variant_sku', 'variant_barcode', 'variant_cost', 'variant_price', 'variant_stock', 'variant_low_stock_threshold',
        ];

        // tax_rate = GST % (Issue #6): "12" and "12%" both mean 12%; every row of a variable product uses the same rate
        $rows = [
            ['simple', 'Cotton Kurta White', 'KURTA-001', '8901234567890', 'Kurta', 'Soft cotton kurta', '350', '599', '5', '45', '10', 'active', '', '', '', '', '', '', ''],
            ['simple', 'Silk Dupatta Red', 'DUP-002', '', 'Dupatta', '', '200', '399', '12%', '30', '5', 'active', '', '', '', '', '', '', ''],
            ['variable', 'Designer Lehenga', 'LEH-001', '', 'Lehenga', 'Embroidered designer lehenga', '1500', '', '12', '', '', 'active', 'Color:Red|Size:M', 'LEH-001-R-M', '8901111000010', '1500', '2499', '5', '2'],
            ['variable', 'Designer Lehenga', 'LEH-001', '', 'Lehenga', 'Embroidered designer lehenga', '1500', '', '12', '', '', 'active', 'Color:Red|Size:L', 'LEH-001-R-L', '8901111000011', '1600', '2699', '3', '2'],
            ['variable', 'Designer Lehenga', 'LEH-001', '', 'Lehenga', 'Embroidered designer lehenga', '1500', '', '12', '', '', 'active', 'Color:Blue|Size:M', 'LEH-001-B-M', '8901111000012', '1500', '2499', '4', '2'],
        ];

        return response()->streamDownload(function () use ($headers, $rows) {
            $h = fopen('php://output', 'w');
            fputcsv($h, $headers);
            foreach ($rows as $r) fputcsv($h, $r);
            fclose($h);
        }, 'products-sample.csv', ['Content-Type' => 'text/csv']);
    }

    /** CSV import columns, matched in any letter case (Issue #7). GST's tax_rate is matched exactly and is not listed. */
    private const IMPORT_COLUMNS = [
        'type', 'name', 'sku', 'barcode', 'category', 'description', 'cost_price', 'selling_price', 'stock_qty',
        'low_stock_threshold', 'status', 'variant_attributes', 'variant_sku', 'variant_barcode', 'variant_cost',
        'variant_price', 'variant_stock', 'variant_low_stock_threshold',
    ];

    /**
     * CSV import (create-only). Issue #7: the file is checked first (readable, UTF-8, byte-order mark, comma separator,
     * headers); then every product is checked BEFORE anything of it is written - a skipped product writes nothing (no
     * category, no product). Invalid optional values are imported as blank / 0 with a warning; every product that is
     * not created counts as skipped, so created + skipped = the products in the file.
     */
    public function bulkImport(Request $request, Store $store)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        // File-level checks: any of these refuses the whole file (nothing is imported)
        $path = (string) $request->file('file')->getRealPath();
        $content = is_readable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            return back()->withErrors(['file' => 'Could not read the uploaded file.']);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            return back()->withErrors(['file' => 'This file is not saved as UTF-8. In Excel use Save As → "CSV UTF-8 (Comma delimited) (*.csv)", then import again.']);
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3); // byte-order mark: removed before parsing, so a quoted first header works too
        }
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $headerRow = $this->importCsvRow($handle);
        if (!$headerRow) {
            fclose($handle);
            return back()->withErrors(['file' => 'CSV is empty.']);
        }
        $header = array_map(fn ($h) => trim((string) $h), $headerRow);
        $layout = $this->importHeaderLayout($header);
        if ($layout['error'] !== null) {
            fclose($handle);
            return back()->withErrors(['file' => $layout['error']]);
        }
        $columns = $layout['columns']; // header position => known column
        $descriptionAt = array_search('description', $columns, true);

        // Group rows by SKU (parent identifier), comparing SKUs trimmed + case-insensitively
        $groups = [];
        $blankHeaderUsed = [];
        $rowNum = 1;
        while (($row = $this->importCsvRow($handle)) !== false) {
            $rowNum++;
            $cells = array_map(fn ($c) => trim((string) $c), $row);
            if (implode('', $cells) === '') {
                continue; // fully blank row, also one of only commas: not a product
            }
            if ($broken = $this->importBrokenRecord($cells, $header, $descriptionAt, $rowNum)) {
                $groups['__error__' . $rowNum] = ['_error' => $broken];
                continue;
            }
            foreach ($layout['blank'] as $i) {
                if (($cells[$i] ?? '') !== '') {
                    $blankHeaderUsed[$i] = true;
                }
            }
            $assoc = array_fill_keys([...self::IMPORT_COLUMNS, 'tax_rate'], ''); // a missing optional column = blank
            foreach ($columns as $i => $col) {
                $assoc[$col] = $cells[$i] ?? '';
            }
            $assoc['_row'] = $rowNum;
            $sku = $assoc['sku'];
            if ($sku === '') {
                $groups['__error__' . $rowNum] = ['_error' => "Row {$rowNum}: SKU is empty — row skipped."];
                continue;
            }
            $groups[SkuService::key($sku)][] = $assoc;
        }
        fclose($handle);

        $errors = $layout['warnings']; // file warnings first
        foreach ($layout['blank'] as $i) {
            if (isset($blankHeaderUsed[$i])) {
                $errors[] = 'Column ' . ($i + 1) . ' has no header — its values were ignored.';
            }
        }

        // Every variant SKU in the file -> the rows using it (to catch duplicates inside the file).
        // Only variable rows: variant columns on a simple row are not used, so they are ignored.
        $variantSkuRows = [];
        foreach ($groups as $rows) {
            if (isset($rows['_error'])) continue;
            foreach ($rows as $r) {
                if (strtolower($r['type']) === 'variable' && $r['variant_sku'] !== '') {
                    $variantSkuRows[SkuService::key($r['variant_sku'])][] = $r['_row'];
                }
            }
        }
        $parentKeys = array_flip(array_filter(array_keys($groups), fn ($k) => !str_starts_with((string) $k, '__error__')));

        $categoriesCache = [];
        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($store, $groups, $variantSkuRows, $parentKeys, &$categoriesCache, &$created, &$skipped, &$errors) {
            $this->skus->lockStore($store); // the first statement: no reads before the lock (Issue #5 rule)
            $reserved = array_merge(array_keys($parentKeys), array_keys($variantSkuRows)); // codes claimed by the file

            foreach ($groups as $skuKey => $rows) {
                if (isset($rows['_error'])) {
                    $errors[] = $rows['_error'];
                    $skipped++;
                    continue;
                }
                $first = $rows[0];
                $sku = $first['sku'];
                $rowNum = $first['_row'];
                $type = strtolower($first['type']);
                $rowList = implode(', ', array_column($rows, '_row'));
                $at = "Row {$rowNum} (SKU {$sku})";

                // Only a variable product may repeat its SKU (one row per variant), with the same name.
                if (count($rows) > 1) {
                    $types = array_unique(array_map(fn ($r) => strtolower($r['type']), $rows));
                    $names = array_unique(array_map(fn ($r) => mb_strtolower($r['name']), $rows));
                    if ($types !== ['variable'] || count($names) > 1) {
                        $errors[] = "Rows {$rowList}: SKU {$sku} appears more than once in the file for different products (only a variable product repeats its SKU, one row per variant) — skipped.";
                        $skipped++;
                        continue;
                    }
                }
                if (isset($variantSkuRows[$skuKey])) {
                    $errors[] = "{$at}: this SKU is also used as a variant SKU on row " . implode(', ', $variantSkuRows[$skuKey]) . ' — skipped.';
                    $skipped++;
                    continue;
                }

                // Product checks (the first row): nothing is written yet; any failure skips the product
                $status = $first['status'] === '' ? 'active' : strtolower($first['status']);
                $problem = null;
                if (!in_array($type, ['simple', 'variable'], true)) {
                    $problem = "{$at}: type must be 'simple' or 'variable' — product skipped.";
                } elseif ($first['name'] === '') {
                    $problem = "{$at}: name is required — product skipped.";
                } elseif (($len = mb_strlen($first['name'])) > 255) {
                    $problem = "{$at}: name is longer than 255 characters ({$len}) — product skipped.";
                } elseif (($len = mb_strlen($sku)) > 100) {
                    $problem = "Row {$rowNum} (SKU " . $this->importShown($sku) . "): sku is longer than 100 characters ({$len}) — product skipped.";
                } elseif (!in_array($status, ['active', 'draft'], true)) {
                    $problem = "{$at}: status \"" . $this->importShown($first['status']) . '" is not valid (use active or draft) — product skipped.';
                } elseif (($len = mb_strlen($first['category'])) > 255) {
                    $problem = "{$at}: category is longer than 255 characters ({$len}) — product skipped.";
                }
                if ($problem !== null) {
                    $errors[] = $problem;
                    $skipped++;
                    continue;
                }

                if ($owner = ($this->skus->taken($store, [$sku])[$skuKey] ?? null)) {
                    $errors[] = "Row {$rowNum} (SKU {$sku}): this SKU is already used by {$owner} — skipped.";
                    $skipped++;
                    continue;
                }

                // GST (Issue #6): the optional tax_rate column gives ONE rate per product (blank or missing = 0%,
                // invalid = 0% plus a warning). Every row of a variable product must give the same effective rate,
                // otherwise the whole product is skipped here - before its category, product or variants are written.
                $taxRows = array_map(fn ($r) => ['row' => $r['_row'], 'raw' => $r['tax_rate'] ?? ''] + $this->importTaxRate($r['tax_rate'] ?? ''), $rows);
                if (count(array_unique(array_map(fn ($t) => sprintf('%.2f', $t['rate']), $taxRows))) > 1) {
                    $found = implode(', ', array_map(fn ($t) => "row {$t['row']}: " . ($t['raw'] === '' ? 'blank = 0%'
                        : ($t['invalid'] ? '"' . mb_strimwidth($t['raw'], 0, 30, '…') . '" invalid = 0%' : $this->formatTaxRate($t['rate']))), $taxRows));
                    $errors[] = "Rows {$rowList} (SKU {$sku}): every row of a variable product must have the same tax_rate ({$found}) — product skipped.";
                    $skipped++;
                    continue;
                }
                $taxRate = $taxRows[0]['rate'];
                $taxWarnings = array_values(array_map(
                    fn ($t) => "Row {$t['row']} (SKU {$sku}): tax_rate \"" . mb_strimwidth($t['raw'], 0, 30, '…') . '" is not a valid GST rate (0–100, e.g. 18 or 18%) — product imported with 0% GST.',
                    array_filter($taxRows, fn ($t) => $t['invalid'])
                ));

                // Product fields (the first row). An invalid value is imported as blank / 0 with a warning.
                $warnings = [];
                $barcode = !empty($first['barcode']) ? $first['barcode'] : null;
                if ($barcode !== null && ($len = mb_strlen($barcode)) > 100) {
                    $warnings[] = "{$at}: barcode is longer than 100 characters ({$len}) — imported without barcode.";
                    $barcode = null;
                }
                $description = $first['description'] ?: null;
                if ($description !== null && strlen($description) > 65535) {
                    $warnings[] = "{$at}: description is longer than 65,535 bytes — imported without description.";
                    $description = null;
                }
                $costPrice = $this->importNumberField($first['cost_price'], false, $at, 'cost_price', 'imported without cost_price', $warnings);

                if ($type === 'simple') {
                    $selling = $this->importNumber($first['selling_price'], false);
                    if ($selling['tooLarge'] ?? ProductPriceLimits::sellingTooLarge($selling['value'] ?? 0)) {
                        // product price limits: over ₹10,00,000 (the highest price an order takes) - the same outcome as
                        // an unreadable price (T6): not saved, and the product is saved as Draft, with its own warning
                        $warnings[] = ProductPriceLimits::csvSellingWarning($at, $this->importShown($first['selling_price']));
                        $selling['value'] = null;
                        $status = 'draft';
                    } elseif ($selling['reason'] !== null) {
                        // T6: an unreadable selling price is not saved, and the product is saved as Draft so it
                        // can't be sold before someone enters the price and makes it Active (status checked above)
                        $warnings[] = "{$at}: selling_price \"" . $this->importShown($first['selling_price']) . '" is not a valid amount (e.g. 1499.50 or 1,499.50) — imported as Draft without selling_price. Enter the selling price and make the product Active before selling it.';
                        $status = 'draft';
                    }
                    $stockQty = $this->importNumberField($first['stock_qty'], true, $at, 'stock_qty', 'imported with stock_qty 0', $warnings) ?? 0;
                    $threshold = $this->importNumberField($first['low_stock_threshold'], true, $at, 'low_stock_threshold', 'imported without low_stock_threshold', $warnings);

                    $imported = $store->products()->create([
                        'name' => $first['name'],
                        'sku' => $sku,
                        'barcode' => $barcode,
                        'type' => 'simple',
                        'category_id' => $this->importCategory($store, $first['category'], $categoriesCache),
                        'description' => $description,
                        'cost_price' => $costPrice,
                        'selling_price' => $selling['value'],
                        'tax_rate' => $taxRate,
                        'stock_qty' => $stockQty,
                        'low_stock_threshold' => $threshold,
                        'status' => $status,
                        'last_restocked_at' => $stockQty > 0 ? now() : null,
                    ]);
                    $this->stock->record($imported, 0, (int) $stockQty, StockService::IMPORT, ['reference' => 'CSV import']);
                    array_push($errors, ...$warnings, ...$taxWarnings);
                    $created++;
                    continue;
                }

                // variable: later rows that disagree with the first row on product details are warned about (the
                // first row's values are used); every variant row is checked before anything is written
                $disagreements = $this->importDisagreements($rows, $sku, $rowList);
                [$variants, $rowMessages] = $this->importVariantRows($store, $rows, $sku, $variantSkuRows, $parentKeys);
                if (!$variants) {
                    array_push($errors, ...$rowMessages);
                    $errors[] = (count($rows) > 1 ? 'Rows' : 'Row') . " {$rowList} (SKU {$sku}): no valid variant rows — product skipped.";
                    $skipped++;
                    continue;
                }

                $product = $store->products()->create([
                    'name' => $first['name'],
                    'sku' => $sku,
                    'barcode' => $barcode,
                    'type' => 'variable',
                    'category_id' => $this->importCategory($store, $first['category'], $categoriesCache),
                    'description' => $description,
                    'cost_price' => $costPrice,
                    'tax_rate' => $taxRate, // every variant uses its product's GST rate
                    'status' => $status,
                ]);

                $totalVariantStock = 0;
                foreach ($variants as $n => $v) {
                    $variantSku = $v['sku'];
                    if ($variantSku === null) {
                        // Default "<SKU>-<n>" (n = the row's position). The existing generator is used when that code is
                        // taken (in the store or this file) or would be longer than 100 characters; nothing is cut short.
                        $variantSku = $sku . '-' . ($v['index'] + 1);
                        if (mb_strlen($variantSku) > 100 || in_array(SkuService::key($variantSku), $reserved, true) || $this->skus->taken($store, [$variantSku])) {
                            $variantSku = $this->skus->generate($store, $reserved);
                        }
                        $reserved[] = SkuService::key($variantSku);
                    }
                    $importedVariant = ProductVariant::create([
                        'product_id' => $product->id,
                        'store_id' => $store->id,
                        'sku' => $variantSku,
                        'barcode' => $v['barcode'],
                        'attributes' => $v['attributes'],
                        'cost_price' => $v['cost'],
                        'price' => $v['price'],
                        'stock_qty' => $v['stock'],
                        'low_stock_threshold' => $v['threshold'],
                        'is_default' => $n === 0, // the first variant actually created
                    ]);
                    $this->stock->record($importedVariant, 0, (int) $v['stock'], StockService::IMPORT, ['reference' => 'CSV import']);
                    $totalVariantStock += $v['stock'];
                }
                if ($totalVariantStock > 0) {
                    $product->update(['last_restocked_at' => now()]);
                }
                array_push($errors, ...$warnings, ...$disagreements, ...$rowMessages, ...$taxWarnings); // only for a product that was actually created
                $created++;
            }
        });

        return back()->with('success', "Import complete: {$created} created, {$skipped} skipped" . (count($errors) ? ", " . count($errors) . " issues" : ""))
            ->with('importErrors', $errors);
    }

    /**
     * Stock edits from the product form are applied as a CHANGE, never as an absolute value.
     * The form sends the stock it showed when it was opened ($loaded) next to the value typed now
     * ($typed); only the difference is applied to the CURRENT stock, under a row lock. So orders
     * and purchases saved while the form was open are kept, and an untouched stock field writes
     * nothing at all. Without $loaded (no baseline sent) the stock is left unchanged.
     * Like Adjust Stock, a decrease never takes stock below zero.
     *
     * @param class-string<Product|ProductVariant> $model
     * @return int the change applied (0 = stock not written)
     */
    private function applyStockEdit(string $model, int $id, int $typed, ?int $loaded): int
    {
        if ($loaded === null || $typed === $loaded) {
            return 0;
        }

        $delta = $typed - $loaded;
        $row = $model::whereKey($id)->lockForUpdate()->first();
        $current = (int) ($row?->stock_qty ?? 0);
        $new = $current + $delta;
        if ($delta < 0) {
            $new = max($new, min($current, 0));
        }
        $model::whereKey($id)->update(['stock_qty' => $new]);

        // Stock history (C3): the change actually applied (after the floor above), recorded as product_edit
        if ($row) {
            $this->stock->record($row, $current, $new, StockService::PRODUCT_EDIT, ['reason' => StockService::PRODUCT_EDIT]);
        }

        return $delta;
    }

    /**
     * Variants are hard-deleted when a product is switched to Simple (all of them) or when a saved variant
     * is left out of the edit form (that one). order_items.variant_id / purchase_items.variant_id are
     * ON DELETE SET NULL, so deleting a used variant would strip it from past orders, invoices, reports
     * and purchase bills, and its stock would vanish. So a variant may only be deleted when it has no order
     * lines, no purchase lines and exactly zero stock; otherwise the whole save is refused (nothing written).
     * The rows are locked first, so an order or purchase saved meanwhile can't slip past the check.
     *
     * @throws ValidationException on `type` (switch to Simple) or `variants` (a removed variant)
     */
    private function assertVariantsDeletable(Product $product, array $validated): void
    {
        $toSimple = $validated['type'] === 'simple';
        $keptIds = $toSimple ? [] : collect($validated['variants'] ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

        $doomed = $product->variants()->whereNotIn('id', $keptIds)->orderBy('id')->lockForUpdate()->get();
        if ($doomed->isEmpty()) {
            return;
        }

        $ids = $doomed->pluck('id')->all();
        $sold = OrderItem::whereIn('variant_id', $ids)->distinct()->pluck('variant_id')->flip();
        $bought = PurchaseItem::whereIn('variant_id', $ids)->distinct()->pluck('variant_id')->flip();

        $blocked = [];
        foreach ($doomed as $variant) {
            $reasons = [];
            if (isset($sold[$variant->id])) $reasons[] = 'appears in past orders';
            if (isset($bought[$variant->id])) $reasons[] = 'appears in purchase bills';
            if ((int) $variant->stock_qty !== 0) $reasons[] = "still has {$variant->stock_qty} in stock";
            if ($reasons) {
                $blocked[] = 'Variant ' . $this->variantName($variant) . ' ' . implode(' and ', $reasons);
            }
        }
        if (!$blocked) {
            return;
        }

        throw ValidationException::withMessages($toSimple
            ? ['type' => 'This product can\'t be changed to Simple: its variants would be deleted. ' . implode('; ', $blocked) . '. '
                . 'Variants used in orders or purchases are kept for history and variant stock is never discarded. '
                . 'Keep it as a Variable product, or archive it and create a new simple product.']
            : ['variants' => implode('; ', $blocked) . ', so it can\'t be removed. '
                . 'A variant can only be removed when it has no orders, no purchases and 0 stock. Reload the page to bring it back.']);
    }

    /**
     * Simple -> Variable: a simple product's stock and its order / purchase history live on the product
     * itself; a variable product's stock lives on its variants. Converting a product that has history or
     * stock would orphan that history and (previously) silently zero the stock. So the conversion is only
     * allowed when the product has no order lines (any status), no purchase lines and exactly 0 stock,
     * and then at least one variant must be submitted. The product row is locked first, so a sale or
     * purchase saved meanwhile can't slip past the check. Nothing has been written when this throws.
     *
     * @throws ValidationException on `type` (blocked) or `variants` (no variant given)
     */
    private function assertConvertibleToVariable(Product $product, array $validated): void
    {
        $stock = (int) Product::whereKey($product->id)->lockForUpdate()->value('stock_qty');

        $reasons = [];
        if (OrderItem::where('product_id', $product->id)->exists()) $reasons[] = 'order history';
        if (PurchaseItem::where('product_id', $product->id)->exists()) $reasons[] = 'purchase history';
        if ($stock > 0) $reasons[] = $stock . ' ' . ($stock === 1 ? 'unit' : 'units') . ' in stock';
        if ($stock < 0) $reasons[] = 'negative stock (' . $stock . ' ' . ($stock === -1 ? 'unit' : 'units') . ')';

        if ($reasons) {
            $list = count($reasons) > 1 ? implode(', ', array_slice($reasons, 0, -1)) . ' and ' . end($reasons) : $reasons[0];
            throw ValidationException::withMessages(['type' => "This product cannot be changed to Variable because it has {$list}. "
                . 'Create a new variable product instead. You can archive the old product once its stock is sold.']);
        }

        if (empty($validated['variants'])) {
            throw ValidationException::withMessages(['variants' => 'Add at least one variant before changing this product to Variable.']);
        }
    }

    /** "Color: Red, Size: M" (SKU X) - built from the attributes column (not ProductVariant::getAttributeLabel()). */
    private function variantName(ProductVariant $variant): string
    {
        $label = collect($variant->getAttributeValue('attributes') ?: [])->map(fn ($v, $k) => "$k: $v")->implode(', ');

        return '"' . ($label !== '' ? $label : "#{$variant->id}") . '"' . ($variant->sku ? " (SKU {$variant->sku})" : '');
    }

    /** Display names for each submitted variant's fields (variants.N.price => "price"); see VARIANT_FIELD_NAMES. */
    private function variantFieldNames(Request $request): array
    {
        $names = [];
        foreach (array_keys((array) $request->input('variants', [])) as $i) {
            foreach (self::VARIANT_FIELD_NAMES as $field => $label) {
                $names["variants.$i.$field"] = $label;
            }
        }

        return $names;
    }

    /** Trimmed variant SKUs keyed like the submitted variants (null = no SKU). */
    private function variantSkus(array $variants): array
    {
        return array_map(fn ($v) => SkuService::clean($v['sku'] ?? null), $variants);
    }

    /**
     * The product SKU and every given variant SKU must be unused in the store (products and
     * variants, case-insensitive, trimmed) and distinct from each other. Caller holds the SKU lock.
     *
     * @throws ValidationException errors on `sku` / `variants.{i}.sku`
     */
    private function assertSkusAvailable(Store $store, ?string $productSku, array $variantSkus, ?int $ignoreProductId): void
    {
        $errors = [];
        $seen = [];
        $fields = ($productSku !== null ? ['sku' => $productSku] : [])
            + collect($variantSkus)->filter()->mapWithKeys(fn ($sku, $i) => ["variants.$i.sku" => $sku])->all();

        foreach ($fields as $field => $sku) {
            $key = SkuService::key($sku);
            if (isset($seen[$key])) {
                $errors[$field] = ["SKU \"$sku\" is used more than once in this product."];
            }
            $seen[$key] = true;
        }

        $taken = $this->skus->taken($store, array_values($fields), $ignoreProductId);
        foreach ($fields as $field => $sku) {
            if (!isset($errors[$field]) && isset($taken[SkuService::key($sku)])) {
                $errors[$field] = ["SKU \"$sku\" is already used by {$taken[SkuService::key($sku)]} in this store. SKUs must be unique."];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * GST rate from a CSV tax_rate cell (Issue #6); the cell is already trimmed. Blank = 0%.
     * Valid: an ordinary decimal - digits with an optional decimal part (18, 18.0, 12.345, 05) or a leading point
     * (.5) - with an optional trailing %, spaces or tabs allowed before it (18%, 18 %). Nothing else: no sign, no
     * comma, no scientific notation (1e1; PHP's is_numeric() would accept it, so it is not used). Rounded to two
     * decimals, then it must be 0-100. An invalid value gives 0% and 'invalid' => true (the caller warns; the
     * product is still imported).
     *
     * @return array{rate: float, invalid: bool}
     */
    private function importTaxRate(string $raw): array
    {
        if ($raw === '') {
            return ['rate' => 0.0, 'invalid' => false];
        }
        if (!preg_match('/^(\d+(?:\.\d+)?|\.\d+)(?:[ \t]*%)?$/', $raw, $m)) {
            return ['rate' => 0.0, 'invalid' => true];
        }
        $rate = round((float) $m[1], 2);
        if ($rate < 0 || $rate > 100) {
            return ['rate' => 0.0, 'invalid' => true];
        }

        return ['rate' => $rate, 'invalid' => false];
    }

    /** 12.35 -> "12.35%", 5.00 -> "5%", 0.50 -> "0.5%" (import messages). */
    private function formatTaxRate(float $rate): string
    {
        return rtrim(rtrim(sprintf('%.2f', $rate), '0'), '.') . '%';
    }

    /** One CSV record, parsed exactly as before (the escape character is given explicitly: PHP 8.4 asks for it). */
    private function importCsvRow($handle): array|false
    {
        return fgetcsv($handle, null, ',', '"', '\\');
    }

    /**
     * Import header (Issue #7): each trimmed cell is matched in any letter case, except GST's tax_rate, which must be
     * written exactly (TAX_RATE etc. are unknown, with a note). A blank cell is a column without a header. A file using
     * semicolons, a column given twice, or a missing required column refuses the whole file.
     *
     * @return array{columns: array<int, string>, blank: list<int>, warnings: list<string>, error: ?string}
     */
    private function importHeaderLayout(array $header): array
    {
        $columns = [];
        $seen = [];
        $blank = [];
        $unknown = [];
        $taxLookalikes = [];
        $duplicate = null;
        foreach ($header as $i => $cell) {
            if ($cell === '') {
                $blank[] = $i;
                continue;
            }
            $lower = strtolower($cell);
            if ($cell === 'tax_rate') {
                $col = 'tax_rate';
            } elseif (in_array($lower, self::IMPORT_COLUMNS, true)) {
                $col = $lower;
            } else {
                if ($lower === 'tax_rate') {
                    $taxLookalikes[] = $cell;
                } else {
                    $unknown[] = $cell;
                }
                continue;
            }
            if (isset($seen[$col])) {
                $duplicate ??= 'Duplicate column: "' . $this->importShown($header[$seen[$col]]) . '" (column ' . ($seen[$col] + 1) . ') and "'
                    . $this->importShown($cell) . '" (column ' . ($i + 1) . ') are the same column. Each column may appear only once.';
                continue;
            }
            $seen[$col] = $i;
            $columns[$i] = $col;
        }

        $missing = array_values(array_diff(['type', 'name', 'sku'], array_keys($seen)));
        $error = null;
        if ($missing && array_filter($header, fn ($c) => str_contains($c, ';'))) {
            $error = 'This file uses semicolons (;) between columns. Save it as a comma-separated file (in Excel: Save As → "CSV UTF-8 (Comma delimited) (*.csv)") and import again.';
        } elseif ($duplicate !== null) {
            $error = $duplicate;
        } elseif ($missing) {
            $error = "Missing required column: {$missing[0]}";
        }

        $warnings = [];
        if ($unknown) {
            $warnings[] = 'Unknown column(s) ignored: ' . implode(', ', array_map(fn ($c) => '"' . $this->importShown($c) . '"', $unknown)) . '.';
        }
        foreach ($taxLookalikes as $cell) {
            $warnings[] = 'Column "' . $this->importShown($cell) . '" ignored: the GST column must be named exactly tax_rate (lowercase)'
                . (isset($seen['tax_rate']) ? '; GST was read from the tax_rate column.' : ' — GST was imported as 0%.');
        }

        return ['columns' => $columns, 'blank' => $blank, 'warnings' => $warnings, 'error' => $error];
    }

    /**
     * A record that can't be read reliably (best effort): a line break in any value except description - usually a
     * quote that isn't closed - or a non-blank value past the last header column - usually an unquoted comma.
     * Returns the message (the record is skipped), or null.
     */
    private function importBrokenRecord(array $cells, array $header, int|false $descriptionAt, int $rowNum): ?string
    {
        foreach ($cells as $i => $value) {
            if ($i !== $descriptionAt && preg_match('/[\r\n]/', $value)) {
                $column = ($header[$i] ?? '') !== '' ? '"' . $this->importShown($header[$i]) . '"' : (string) ($i + 1);

                return "Row {$rowNum}: the value in column {$column} contains a line break, usually caused by a quote (\") that is not closed — row skipped. "
                    . 'Later rows may have been read into this value; check the quotes and import those rows again.';
            }
        }
        $last = count($cells) - 1;
        while ($last >= 0 && $cells[$last] === '') {
            $last--;
        }
        if ($last >= count($header)) {
            return "Row {$rowNum}: has more values (" . ($last + 1) . ') than the header has columns (' . count($header)
                . '), usually caused by a comma inside a value that is not in quotes — row skipped.';
        }

        return null;
    }

    /**
     * Strict number reading for the import (Issue #7). Accepted: plain digits with an optional decimal part (".5" too),
     * or digits grouped with commas in threes (1,234,567.50) or the Indian way (12,34,567.50); a grouped number may not
     * start with 0. Commas are removed only after the whole value matched. Amounts are rounded to 2 decimals and may be
     * at most 99,999,999.99 (decimal(10,2)); whole numbers allow no decimal point and at most 2,147,483,647 (int).
     * Blank = no value and no problem; invalid = no value and the reason (and tooLarge for an amount over the maximum).
     *
     * @return array{value: int|float|null, reason: ?string, tooLarge?: true}
     */
    private function importNumber(string $raw, bool $whole): array
    {
        if ($raw === '') {
            return ['value' => null, 'reason' => null];
        }
        $digits = '(?:[1-9]\d{0,2}(?:,\d{3})+|[1-9]\d?(?:,\d{2})*,\d{3}|\d+)';
        $unsigned = str_starts_with($raw, '-') ? substr($raw, 1) : $raw;
        if (!preg_match("/^(?:{$digits}(?:\.\d+)?|\.\d+)$/D", $unsigned)) {
            return ['value' => null, 'reason' => $whole ? 'is not a valid whole number (e.g. 25 or 1,000)' : 'is not a valid amount (e.g. 1499.50 or 1,499.50)'];
        }
        if ($unsigned !== $raw) {
            return ['value' => null, 'reason' => 'cannot be negative'];
        }
        $plain = str_replace(',', '', $raw);
        if ($whole) {
            if (str_contains($plain, '.')) {
                return ['value' => null, 'reason' => 'must be a whole number'];
            }
            $significant = ltrim($plain, '0');
            if (strlen($significant) > 10 || (int) $significant > 2147483647) {
                return ['value' => null, 'reason' => 'is too large (maximum 2,147,483,647)'];
            }

            return ['value' => (int) $plain, 'reason' => null];
        }
        $value = round((float) $plain, 2);
        if ($value > 99999999.99) {
            // tooLarge: a readable amount over the column - a selling price gets the price-limit warning instead
            return ['value' => null, 'reason' => 'is too large (maximum 99,999,999.99)', 'tooLarge' => true];
        }

        return ['value' => $value, 'reason' => null];
    }

    /** An optional number field: the value (null when blank or invalid); an invalid value adds "<problem> — <outcome>." */
    private function importNumberField(string $raw, bool $whole, string $at, string $field, string $outcome, array &$warnings): int|float|null
    {
        $number = $this->importNumber($raw, $whole);
        if ($number['reason'] !== null) {
            $warnings[] = "{$at}: {$field} \"" . $this->importShown($raw) . "\" {$number['reason']} — {$outcome}.";
        }

        return $number['value'];
    }

    /**
     * Strict "Key:Value|Key:Value": every part needs a key and a value (after trimming; only the first colon splits),
     * and a key may appear only once in any letter case. Returns the attributes, or the problem.
     */
    private function importAttributes(string $raw): array|string
    {
        $pairs = [];
        foreach (explode('|', $raw) as $part) {
            $kv = explode(':', $part, 2);
            if (count($kv) !== 2 || trim($kv[0]) === '' || trim($kv[1]) === '') {
                return 'variant_attributes "' . $this->importShown($raw) . '" is not in the format Key:Value|Key:Value';
            }
            $pairs[] = [trim($kv[0]), trim($kv[1])];
        }
        $attributes = [];
        $seen = [];
        foreach ($pairs as [$key, $value]) {
            if (isset($seen[mb_strtolower($key)])) {
                return 'variant_attributes repeats "' . $this->importShown($key) . '"';
            }
            $seen[mb_strtolower($key)] = true;
            $attributes[$key] = $value;
        }

        return $attributes;
    }

    /**
     * Checks every variant row of a variable product before anything is written. A row is skipped (with its reason) for
     * a blank required value, bad attributes, an invalid variant_price, a variant SKU that is too long, repeated in the
     * file, a product SKU in the file or already used in the store, or an attribute combination already accepted
     * (ignoring order and letter case). A kept row's invalid optional values become blank / 0 with a warning.
     *
     * @return array{0: list<array>, 1: list<string>} [valid variants, messages in row order]
     */
    private function importVariantRows(Store $store, array $rows, string $sku, array $variantSkuRows, array $parentKeys): array
    {
        $variants = [];
        $messages = [];
        $combinations = [];
        foreach ($rows as $i => $r) {
            $at = "Row {$r['_row']} (SKU {$sku})";
            $missing = array_values(array_filter(['variant_attributes', 'variant_price', 'variant_stock'], fn ($c) => $r[$c] === ''));
            if ($missing) {
                $messages[] = "{$at}: variant row needs variant_attributes, variant_price and variant_stock (missing: " . implode(', ', $missing) . ') — variant skipped.';
                continue;
            }
            $attributes = $this->importAttributes($r['variant_attributes']);
            if (is_string($attributes)) {
                $messages[] = "{$at}: {$attributes} — variant skipped.";
                continue;
            }
            $price = $this->importNumber($r['variant_price'], false);
            if ($price['tooLarge'] ?? ProductPriceLimits::sellingTooLarge($price['value'] ?? 0)) {
                // product price limits: over ₹10,00,000 - that variant is skipped, like any other invalid variant_price
                $messages[] = ProductPriceLimits::csvVariantWarning($at, $this->importShown($r['variant_price']));
                continue;
            }
            if ($price['reason'] !== null) {
                $messages[] = "{$at}: variant_price \"" . $this->importShown($r['variant_price']) . "\" {$price['reason']} — variant skipped.";
                continue;
            }
            $variantSku = $r['variant_sku'] !== '' ? $r['variant_sku'] : null;
            if ($variantSku !== null) {
                $vKey = SkuService::key($variantSku);
                $skuProblem = null;
                if (($len = mb_strlen($variantSku)) > 100) {
                    $skuProblem = "variant_sku is longer than 100 characters ({$len})";
                } elseif (count($variantSkuRows[$vKey]) > 1) {
                    $skuProblem = "variant SKU {$variantSku} is used on more than one row (rows " . implode(', ', $variantSkuRows[$vKey]) . ')';
                } elseif (isset($parentKeys[$vKey])) {
                    $skuProblem = "variant SKU {$variantSku} is also a product SKU in this file";
                } elseif ($owner = ($this->skus->taken($store, [$variantSku])[$vKey] ?? null)) {
                    $skuProblem = "variant SKU {$variantSku} is already used by {$owner}";
                }
                if ($skuProblem !== null) {
                    $messages[] = "{$at}: {$skuProblem} — variant skipped.";
                    continue;
                }
            }
            $normalised = [];
            foreach ($attributes as $key => $value) {
                $normalised[mb_strtolower((string) $key)] = mb_strtolower($value);
            }
            ksort($normalised, SORT_STRING);
            $combination = json_encode($normalised, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE);
            if (isset($combinations[$combination])) {
                $messages[] = "{$at}: variant_attributes \"" . $this->importShown($r['variant_attributes']) . "\" duplicates row {$combinations[$combination]} — variant skipped.";
                continue;
            }
            $combinations[$combination] = $r['_row'];

            $kept = [];
            $barcode = !empty($r['variant_barcode']) ? $r['variant_barcode'] : null;
            if ($barcode !== null && ($len = mb_strlen($barcode)) > 100) {
                $kept[] = "{$at}: variant_barcode is longer than 100 characters ({$len}) — variant imported without variant_barcode.";
                $barcode = null;
            }
            $cost = $this->importNumberField($r['variant_cost'], false, $at, 'variant_cost', 'variant imported without variant_cost', $kept);
            $stock = $this->importNumberField($r['variant_stock'], true, $at, 'variant_stock', 'variant imported with variant_stock 0', $kept) ?? 0;
            $threshold = $this->importNumberField($r['variant_low_stock_threshold'], true, $at, 'variant_low_stock_threshold', 'variant imported without variant_low_stock_threshold', $kept);
            array_push($messages, ...$kept);

            $variants[] = ['index' => $i, 'sku' => $variantSku, 'barcode' => $barcode, 'attributes' => $attributes,
                'cost' => $cost, 'price' => $price['value'], 'stock' => $stock, 'threshold' => $threshold];
        }

        return [$variants, $messages];
    }

    /**
     * Variable product: product details come from the first row. One warning per field where a later row differs
     * (name in letter case only - other name differences are skipped earlier; status normalised; category ignoring
     * letter case like the category lookup; cost_price by value; description and barcode as written).
     */
    private function importDisagreements(array $rows, string $sku, string $rowList): array
    {
        $normalise = [
            'name' => fn (string $v) => $v,
            'barcode' => fn (string $v) => $v,
            'category' => fn (string $v) => strtolower($v),
            'description' => fn (string $v) => $v,
            'cost_price' => function (string $v) {
                $number = $this->importNumber($v, false);

                return $number['reason'] !== null ? "invalid:{$v}" : ($number['value'] === null ? '' : sprintf('%.2f', $number['value']));
            },
            'status' => fn (string $v) => $v === '' ? 'active' : strtolower($v),
        ];
        $first = $rows[0];
        $warnings = [];
        foreach ($normalise as $field => $normaliser) {
            $base = $normaliser($first[$field]);
            $differ = array_filter(array_slice($rows, 1), fn ($r) => $normaliser($r[$field]) !== $base);
            if ($differ) {
                $found = array_map(fn ($r) => "row {$r['_row']}: " . ($r[$field] === '' ? 'blank' : '"' . $this->importShown($r[$field]) . '"'), [$first, ...$differ]);
                $warnings[] = "Rows {$rowList} (SKU {$sku}): {$field} differs between rows (" . implode('; ', $found) . ") — row {$first['_row']}'s value used.";
            }
        }

        return $warnings;
    }

    /** The store's category with this name (any letter case), created when missing; null for a blank name. */
    private function importCategory(Store $store, string $name, array &$cache): ?int
    {
        if (empty($name)) {
            return null;
        }
        $key = strtolower($name);
        if (!isset($cache[$key])) {
            $cat = $store->categories()->whereRaw('LOWER(name) = ?', [$key])->first()
                ?: $store->categories()->create(['name' => $name]);
            $cache[$key] = $cat->id;
        }

        return $cache[$key];
    }

    /** A value as shown in import messages: at most 30 characters (longer ones end with "…"). */
    private function importShown(string $value): string
    {
        return mb_strimwidth($value, 0, 30, '…');
    }

    /**
     * Normalize variant attributes to a flat key→value object.
     * Accepts either format from the form:
     *   - [{key: 'Color', value: 'Red'}, ...] (current Product form UI)
     *   - {Color: 'Red', Size: 'M'} (legacy / seeded)
     */
    private function normalizeAttributes($attrs): array
    {
        if (!is_array($attrs)) return [];

        $isAssoc = array_keys($attrs) !== range(0, count($attrs) - 1);
        if ($isAssoc) {
            return array_filter($attrs, fn ($v, $k) => $k !== '' && $v !== null && $v !== '', ARRAY_FILTER_USE_BOTH);
        }

        $out = [];
        foreach ($attrs as $row) {
            if (!is_array($row)) continue;
            $key = trim((string) ($row['key'] ?? ''));
            $val = $row['value'] ?? '';
            if ($key !== '' && $val !== '') {
                $out[$key] = $val;
            }
        }
        return $out;
    }
}
