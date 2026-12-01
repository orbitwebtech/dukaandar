<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\CouponService;
use App\Services\StockService;
use App\Support\DiscountLimits;
use App\Support\OrderAmountLimits;
use App\Support\OrderStatusTransitions;
use App\Support\ProductImages;
use App\Support\WhatsappNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class OrderController extends Controller
{
    /**
     * Orders audit C1: an order may only use a customer of its own store. The same message for another store's
     * customer and for an id that doesn't exist, so nothing about another store is revealed.
     */
    private const CUSTOMER_UNAVAILABLE = 'The selected customer is not available in this store.';

    /** Orders audit M3: a save from a page opened before someone else changed the order (see orderVersion()). */
    private const STALE_ORDER_PAGE = 'This order was changed by someone else after you opened this page (for example its status or payment). '
        . 'Nothing was saved. Reload the page to see the latest version, then try again.';

    /**
     * Stock history (ledger): every order operation that moves stock takes a snapshot of its locked stock rows
     * before moveStock() and records the NET change per row (StockService::recordChanges) as the LAST step of its
     * transaction - after customer stats, coupons and (for a delete) the order row itself - so the ledger insert
     * never lengthens the time between the order's existing locks (MySQL test L5-c). The stock rules, the
     * arithmetic in moveStock() and the lock order are unchanged.
     */
    public function __construct(private StockService $stock)
    {
    }

    /**
     * People an order may be attributed to: the organization owner plus any
     * store members with the "sales" role. Returned owner-first, then A–Z.
     */
    private function salesPeople(Store $store)
    {
        $owner = $store->organization->owner;

        $people = collect();
        if ($owner) {
            $people->push(['id' => $owner->id, 'name' => $owner->name, 'is_owner' => true]);
        }

        $store->users()
            ->wherePivot('role', 'sales')
            ->orderBy('name')
            ->get(['users.id', 'users.name'])
            ->each(function ($u) use ($people, $owner) {
                if (!$owner || $u->id !== $owner->id) {
                    $people->push(['id' => $u->id, 'name' => $u->name, 'is_owner' => false]);
                }
            });

        return $people->values();
    }

    /**
     * Who to pre-select: the current user if they're assignable, otherwise the
     * first salesperson, otherwise the owner (per "no salesperson → owner").
     */
    private function defaultSalesUserId($people, ?int $currentUserId): ?int
    {
        if ($currentUserId && $people->contains('id', $currentUserId)) {
            return $currentUserId;
        }

        $firstSales = $people->firstWhere('is_owner', false);
        if ($firstSales) {
            return $firstSales['id'];
        }

        return $people->firstWhere('is_owner', true)['id'] ?? null;
    }
    public function index(Request $request, Store $store)
    {
        $query = $store->orders()->with('customer:id,name,whatsapp');

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
            });
        }

        if ($status = $request->input('status')) $query->where('status', $status);
        if ($paymentStatus = $request->input('payment_status')) $query->where('payment_status', $paymentStatus);

        $orders = $query->orderBy('created_at', 'desc')
            ->paginate($request->input('per_page', 10))
            ->withQueryString();

        return Inertia::render('Vendor/Orders/Index', [
            'orders' => $orders,
            'filters' => $request->only(['search', 'status', 'payment_status']),
        ]);
    }

    public function create(Request $request, Store $store)
    {
        $customers = $store->customers()->orderBy('name')->get(['id', 'name', 'whatsapp']);
        $products = $store->products()->where('status', 'active')->with('variants')->get()
            ->each(fn (Product $p) => $p->setAttribute('main_image', ProductImages::mainThumb($p))); // P5: picker / line thumbnails, display only

        $salesPeople = $this->salesPeople($store);

        $settings = [
            'invoice_prefix' => $store->getSetting('invoice_prefix', 'ORD'),
            'google_review_link' => $store->getSetting('google_review_link'),
            'review_text' => $store->getSetting('review_text'),
            'review_reprompt_interval' => $store->getSetting('review_reprompt_interval', '3'),
            'whatsapp_template' => $store->getSetting('whatsapp_template'),
            'shop_name' => $store->getSetting('shop_name'),
            'prices_include_tax' => $store->getSetting('prices_include_tax') === '1',
        ];

        return Inertia::render('Vendor/Orders/Form', [
            'customers' => $customers,
            'products' => $products,
            'nextOrderNumber' => Order::generateOrderNumber($store->id),
            'settings' => $settings,
            'salesPeople' => $salesPeople,
            'defaultSalesUserId' => $this->defaultSalesUserId($salesPeople, $request->user()?->id),
            'limits' => OrderAmountLimits::forForm(), // L3: the form applies these itself (it keeps no copy)
            'reservedStock' => $this->reservedStockForForm($store, null), // M6: the lines show available / reserved
        ]);
    }

    public function store(Request $request, Store $store, CouponService $coupons)
    {
        $validated = $request->validate([
            'customer_id' => $this->customerRule($store), // C1: a customer of THIS store only
            'new_customer' => 'nullable|array',
            'new_customer.name' => 'required_without:customer_id|string|max:255',
            'new_customer.whatsapp' => 'required_without:customer_id|string|max:20',
            'sales_user_id' => ['required', Rule::in($this->salesPeople($store)->pluck('id')->all())],
            'order_date' => 'required|date',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.variant_id' => 'nullable|exists:product_variants,id',
            // L3: business limits - every status, cancelled included (validation runs before the stock check); at most 2 decimals
            'items.*.qty' => 'bail|required|integer|min:1|max:' . OrderAmountLimits::QTY_MAX,
            'items.*.unit_price' => ['bail', 'required', 'numeric', OrderAmountLimits::finite(OrderAmountLimits::UNIT_PRICE_TOO_LARGE), 'min:0',
                'max:' . OrderAmountLimits::UNIT_PRICE_MAX, 'decimal:0,2'],
            'items.*.line_discount_type' => 'nullable|in:flat,percent',
            'items.*.line_discount_value' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|in:flat,percent',
            'discount_value' => 'nullable|numeric|min:0',
            'shipping_cost' => ['bail', 'nullable', 'numeric', OrderAmountLimits::finite(OrderAmountLimits::SHIPPING_TOO_LARGE), 'min:0',
                'max:' . OrderAmountLimits::SHIPPING_MAX, 'decimal:0,2'], // L3
            'payment_method' => 'required|in:cash,upi,bank_transfer,card',
            'payment_status' => 'required|in:paid,pending,partial',
            'notes' => 'nullable|string|max:' . OrderAmountLimits::NOTES_MAX, // L3: characters (Hindi included)
            'coupon_code' => 'nullable|string',
            'status' => 'nullable|in:draft,confirmed,delivered,cancelled',
        ], [
            'sales_user_id.required' => 'Please select a salesperson for this order.',
            'sales_user_id.in' => 'The selected salesperson is not valid for this store.',
        ] + $this->customerMessages() + $this->quickAddMessages() + OrderAmountLimits::messages());

        // H1: a discount over its limit is refused - pure arithmetic, before any query, lock or write
        $this->refuseDiscountsOverTheLimit($validated);

        // H4: a quick-add customer's WhatsApp number must be valid and not already one of this store's customers
        // (checked before any transaction or lock; a duplicate saved meanwhile is caught at the insert below)
        $quickAddWhatsapp = $this->quickAddWhatsapp($store, $validated);

        // Products / variants must belong to this store; new lines need an Active product
        // (a quick check before any lock is taken; repeated on the locked rows below)
        if ($productErrors = $this->validateOrderProducts($store, $validated['items'])) {
            return back()->withErrors($productErrors)->withInput()->with('error', reset($productErrors));
        }

        // Issue #5: the rest is ONE transaction. The store row is locked first (order numbers are generated one
        // at a time), then the products and variants of the lines (ascending id). Stock is checked and moved on
        // those locked rows, and a refusal (stock, coupon) rolls back everything already written.
        [$order, $stockSkipped] = DB::transaction(function () use ($store, $validated, $coupons, $quickAddWhatsapp) {
            $this->lockStoreRow($store);
            $locked = $this->lockStockRows($store, $validated['items']);

            if ($productErrors = $this->validateOrderProducts($store, $validated['items'], null, $locked)) {
                $this->refuse($productErrors, reset($productErrors));
            }

            // Stock check (skip if cancelled — those don't reserve stock); lines of the same item are summed.
            // M6: a draft, a confirmed order and a walk-in (delivered) sale must all fit what is AVAILABLE - stock on hand
            // less the units other Confirmed orders reserve (read here, under the stock-row locks)
            if (($validated['status'] ?? 'delivered') !== 'cancelled') {
                $reserved = $this->reservedByOtherOrders($store, $locked, null);
                if ($stockErrors = $this->checkStockAvailability($validated['items'], $locked, [], $reserved)) {
                    $this->refuse($stockErrors, reset($stockErrors)); // H3: the first stock message in the top banner too
                }
            }

            // C1: the customer is read through THIS store, once; the same row is used for the coupon, stats and auto-coupons
            $customer = $this->storeCustomer($store, $validated['customer_id'] ?? null);
            if (!$customer && !empty($validated['new_customer'])) {
                $customer = $this->createQuickAddCustomer($store, $validated['new_customer']['name'], $quickAddWhatsapp); // H4
            }
            $customerId = $customer?->id;

            $subtotal = 0;
            $processedItems = [];
            foreach ($validated['items'] as $item) {
                $lineSubtotal = $item['qty'] * $item['unit_price'];
                $lineDiscountAmount = 0;

                if (!empty($item['line_discount_value']) && $item['line_discount_value'] > 0) {
                    $lineDiscountAmount = $item['line_discount_type'] === 'percent'
                        ? $lineSubtotal * ($item['line_discount_value'] / 100)
                        : $item['line_discount_value'];
                }

                $lineTotal = $lineSubtotal - $lineDiscountAmount;
                $subtotal += $lineTotal;

                $processedItems[] = [
                    ...$item,
                    'line_discount_amount' => round($lineDiscountAmount, 2),
                    'line_total' => DiscountLimits::money($lineTotal), // H1: rounded as before, never -0.0
                ];
            }

            $orderDiscountAmount = 0;
            $discountType = $validated['discount_type'] ?? null;
            $discountValue = $validated['discount_value'] ?? 0;
            $couponIssuance = null;

            if (!empty($validated['coupon_code'])) {
                // Locked: two orders can't redeem the same single-use issuance (Issue #5)
                $couponIssuance = $customer
                    ? $coupons->lockValidIssuance($store, $customer, $validated['coupon_code'])
                    : null;

                if (!$couponIssuance) {
                    $this->refuse(['coupon_code' => 'This coupon is invalid, expired, or not issued to this customer.']);
                }

                $coupon = $couponIssuance->coupon;
                if ((float)$coupon->min_order_value > $subtotal) {
                    $this->refuse(['coupon_code' => "Order subtotal must be at least ₹{$coupon->min_order_value} to use this coupon."]);
                }

                $orderDiscountAmount = $coupons->calculateDiscount($coupon, $subtotal);
                $discountType = $coupon->discount_type;
                $discountValue = $coupon->discount_value;
            } elseif (!empty($validated['discount_value']) && $validated['discount_value'] > 0) {
                $orderDiscountAmount = $discountType === 'percent'
                    ? $subtotal * ($discountValue / 100)
                    : $discountValue;
            }

            $pricesIncludeTax = $store->getSetting('prices_include_tax') === '1';
            // H2: GST on the amount after the order discount / coupon
            [$processedItems, $taxTotal] = $this->applyLineTaxes($processedItems, $pricesIncludeTax, [], (float) $orderDiscountAmount);

            $shippingCost = round((float) ($validated['shipping_cost'] ?? 0), 2);
            $total = ($pricesIncludeTax
                ? $subtotal - $orderDiscountAmount
                : $subtotal + $taxTotal - $orderDiscountAmount) + $shippingCost;

            // L3: every amount this order writes must fit its column - checked on exactly the values written below (no query)
            $savedSubtotal = DiscountLimits::money($subtotal); // H1: never -0.0
            $savedDiscount = DiscountLimits::money($orderDiscountAmount); // H1: never -0.0
            $savedTotal = round(max(0, $total), 2);
            $this->refuseAmountsOverCapacity($processedItems, ['subtotal' => $savedSubtotal, 'discount_value' => $discountValue,
                'discount_amount' => $savedDiscount, 'tax_total' => $taxTotal, 'shipping_cost' => $shippingCost, 'total' => $savedTotal]);

            $order = $store->orders()->create([
                'order_number' => Order::generateOrderNumber($store->id), // under the store row lock
                'customer_id' => $customerId,
                'sales_user_id' => $validated['sales_user_id'],
                'order_date' => $validated['order_date'],
                'subtotal' => $savedSubtotal,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $savedDiscount,
                'tax_total' => $taxTotal,
                'prices_include_tax' => $pricesIncludeTax,
                'shipping_cost' => $shippingCost,
                'total' => $savedTotal,
                'payment_method' => $validated['payment_method'],
                'payment_status' => $validated['payment_status'],
                'status' => $validated['status'] ?? 'delivered',
                'notes' => $validated['notes'] ?? null,
                'coupon_code' => $couponIssuance ? $couponIssuance->coupon->code : ($validated['coupon_code'] ?? null),
            ]);

            // M1: an order saved as cancelled holds no coupon - the coupon is checked and shown on it, but not used up
            if ($couponIssuance && ($validated['status'] ?? 'delivered') !== 'cancelled') {
                $coupons->redeem($couponIssuance, $order->id);
            }

            // Cost snapshot: the product / variant cost at the moment the order is saved
            $unitCosts = OrderItem::currentUnitCosts($processedItems);

            foreach ($processedItems as $i => $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'store_id' => $store->id,
                    'product_id' => $item['product_id'],
                    'variant_id' => $item['variant_id'] ?? null,
                    'qty' => $item['qty'],
                    'unit_price' => $item['unit_price'],
                    'unit_cost' => $unitCosts[$i],
                    'line_discount_type' => $item['line_discount_type'] ?? null,
                    'line_discount_value' => $item['line_discount_value'] ?? 0,
                    'line_discount_amount' => $item['line_discount_amount'],
                    'line_total' => $item['line_total'],
                    'tax_rate' => $item['tax_rate'],
                    'tax_amount' => $item['tax_amount'],
                ]);
            }

            // Decrement stock if order is created as delivered (on the locked rows)
            $stockSkipped = 0;
            $stockBefore = null;
            if ($order->status === 'delivered') {
                $stockBefore = $this->stock->snapshot($locked);
                $stockSkipped = $this->moveStock($processedItems, $locked, true);
            }

            if ($customer) {
                $customer->updateStats();
                if ($order->status === 'delivered') {
                    $coupons->autoIssueFor($customer);
                }
            }

            // Stock history: the LAST step of the transaction (after customer stats and coupons)
            if ($stockBefore !== null) {
                $this->stock->recordChanges($locked, $stockBefore, StockService::SALE, ['order' => $order]);
            }

            return [$order, $stockSkipped];
        }, 3);

        // F1: without orders.read the order page is closed to this user - back to a new order form, with the
        // confirmation and the new order's number
        if (!$request->user()->hasPermission($store, 'orders.read')) {
            return redirect()->route('orders.create')
                ->with('success', "Order {$order->order_number} created successfully." . $this->stockSkippedNote($stockSkipped));
        }

        return redirect()->route('orders.show', $order)->with('success', 'Order created successfully.' . $this->stockSkippedNote($stockSkipped));
    }

    public function show(Store $store, Order $order)
    {
        $order->load([
            // N8: only the customer fields this page uses - name / whatsapp (the order, invoice and WhatsApp workflow),
            // reviewed_at (the review reminder), deleted_at (the "Deleted customer" badge) - never the private profile
            'customer:id,name,whatsapp,reviewed_at,deleted_at',
            'salesPerson:id,name',
            'items.product:id,name,sku,type',
            'items.variant',
        ]);

        $settings = [
            'shop_name' => $store->getSetting('shop_name'),
            'google_review_link' => $store->getSetting('google_review_link'),
            'review_text' => $store->getSetting('review_text'),
            'review_reprompt_interval' => (int)$store->getSetting('review_reprompt_interval', '3'),
            'whatsapp_template' => $store->getSetting('whatsapp_template'),
            'whatsapp_number' => $store->getSetting('whatsapp_number'),
        ];

        $invoiceLink = \Illuminate\Support\Facades\URL::signedRoute('public.invoice', ['order' => $order->id]);

        $activeCoupons = CouponIssuance::with('coupon:id,code,name,discount_type,discount_value,min_order_value')
            ->where('customer_id', $order->customer_id)
            ->whereHas('coupon', fn ($q) => $q->where('store_id', $store->id))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('issued_at')
            ->get()
            ->map(fn ($i) => [
                'id' => $i->id,
                'code' => $i->coupon->code,
                'name' => $i->coupon->name,
                'discount' => $i->coupon->discount_type === 'percent'
                    ? $i->coupon->discount_value . '%'
                    : '₹' . $i->coupon->discount_value,
                'min_order_value' => (float) $i->coupon->min_order_value,
                'expires_at' => $i->expires_at,
            ])
            ->values();

        return Inertia::render('Vendor/Orders/Show', [
            'order' => $order,
            'settings' => $settings,
            'invoiceLink' => $invoiceLink,
            'orderVersion' => $this->orderVersion($order), // M3: sent back by the status / payment dropdowns
            'allowedStatuses' => OrderStatusTransitions::allowedFrom($order->status), // M5: the others are greyed out
            'activeCoupons' => $activeCoupons,
        ]);
    }

    public function edit(Request $request, Store $store, Order $order)
    {
        // N1: the lines in id order - the order update() matches the saved lines in (lockOrder), so the form's totals
        // preview (resources/js/lib/orderTotals.js) matches them the same way
        // N8: no customer record - the form uses order.customer_id and the minimal picker list below
        $order->load(['items' => fn ($q) => $q->orderBy('id'), 'items.product', 'items.variant']);

        // C2: the active customers, plus this order's own customer if it has since been deleted (the order may keep
        // it; the form marks it "(deleted)" by its deleted_at). Never another deleted customer.
        $customers = $store->customers()->withTrashed()
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('id', $order->customer_id))
            ->orderBy('name')->get(['id', 'name', 'whatsapp', 'deleted_at']);
        $products = $store->products()->where('status', 'active')->with('variants')->get()
            ->each(fn (Product $p) => $p->setAttribute('main_image', ProductImages::mainThumb($p))); // P5: picker / line thumbnails, display only

        $salesPeople = $this->salesPeople($store);

        return Inertia::render('Vendor/Orders/Form', [
            'order' => $order,
            'customers' => $customers,
            'products' => $products,
            'nextOrderNumber' => $order->order_number,
            'settings' => [
                // N1: the "prices include tax" mode this order was SAVED with - update() keeps it (M2), so the form's
                // totals preview uses it too. (A new order's form gets the store's current setting, in create().)
                'prices_include_tax' => (bool) $order->prices_include_tax,
            ],
            'salesPeople' => $salesPeople,
            'defaultSalesUserId' => $this->defaultSalesUserId($salesPeople, $request->user()?->id),
            'limits' => OrderAmountLimits::forForm(), // L3: the form applies these itself (it keeps no copy)
            'orderVersion' => $this->orderVersion($order), // M3: the form sends back the version it was opened with
            'allowedStatuses' => OrderStatusTransitions::allowedFrom($order->status), // M5: from the SAVED status; the others are greyed out
            'reservedStock' => $this->reservedStockForForm($store, $order->id), // M6: other orders' reservations (not its own)
        ]);
    }

    public function update(Request $request, Store $store, Order $order, CouponService $coupons)
    {
        $validated = $request->validate([
            'customer_id' => $this->customerRule($store, $order), // C1: a customer of THIS store only; C2: active, or this order's own
            'new_customer' => 'nullable|array',
            'new_customer.name' => 'required_without:customer_id|string|max:255',
            'new_customer.whatsapp' => 'required_without:customer_id|string|max:20',
            'sales_user_id' => ['required', Rule::in($this->salesPeople($store)->pluck('id')->all())],
            'order_date' => 'required|date',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.variant_id' => 'nullable|exists:product_variants,id',
            // L3: business limits - every status, cancelled included (validation runs before the stock check); at most 2 decimals
            'items.*.qty' => 'bail|required|integer|min:1|max:' . OrderAmountLimits::QTY_MAX,
            'items.*.unit_price' => ['bail', 'required', 'numeric', OrderAmountLimits::finite(OrderAmountLimits::UNIT_PRICE_TOO_LARGE), 'min:0',
                'max:' . OrderAmountLimits::UNIT_PRICE_MAX, 'decimal:0,2'],
            'items.*.line_discount_type' => 'nullable|in:flat,percent',
            'items.*.line_discount_value' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|in:flat,percent',
            'discount_value' => 'nullable|numeric|min:0',
            'shipping_cost' => ['bail', 'nullable', 'numeric', OrderAmountLimits::finite(OrderAmountLimits::SHIPPING_TOO_LARGE), 'min:0',
                'max:' . OrderAmountLimits::SHIPPING_MAX, 'decimal:0,2'], // L3
            'payment_method' => 'required|in:cash,upi,bank_transfer,card',
            'payment_status' => 'required|in:paid,pending,partial',
            'status' => 'required|in:draft,confirmed,delivered,cancelled',
            'notes' => 'nullable|string|max:' . OrderAmountLimits::NOTES_MAX, // L3: characters (Hindi included)
            'coupon_code' => 'nullable|string',
            'order_version' => 'nullable|string|max:64', // M3: the version the edit page was opened with
        ], [
            'sales_user_id.required' => 'Please select a salesperson for this order.',
            'sales_user_id.in' => 'The selected salesperson is not valid for this store.',
        ] + $this->customerMessages() + $this->quickAddMessages() + OrderAmountLimits::messages());

        // H1: a discount over its limit is refused - pure arithmetic, before any query, lock or write
        $this->refuseDiscountsOverTheLimit($validated);

        // H4: a quick-add customer's WhatsApp number must be valid and not already one of this store's customers
        // (checked before any transaction or lock; a duplicate saved meanwhile is caught at the insert below)
        $quickAddWhatsapp = $this->quickAddWhatsapp($store, $validated);

        // Products / variants must belong to this store; new lines need an Active product
        // (checked before anything is written, e.g. the on-the-fly customer below; repeated under the locks)
        if ($productErrors = $this->validateOrderProducts($store, $validated['items'], $order)) {
            return back()->withErrors($productErrors)->withInput()->with('error', reset($productErrors));
        }

        // Issue #5: the rest is ONE transaction. The order row is locked first and re-read (its status and lines
        // may have changed since the route loaded it), then the products and variants of its old and new lines
        // (ascending id). A refusal (stock, coupon) rolls back everything already written.
        [$order, $skippedLines] = DB::transaction(function () use ($store, $order, $validated, $coupons, $quickAddWhatsapp) {
            $order = $this->lockOrder($store, $order);
            if (!$order) {
                abort(404);
            }
            // M3: the edit page must still show the order as it is now - checked under its lock, before anything is written
            $this->refuseStaleOrderPage($order, $validated['order_version'] ?? null);
            // M5: the new status must be allowed from the status as it is now (under the lock), before anything is written
            $this->refuseBlockedStatusChange($order, $validated['status']);

            $oldStatus = $order->status;
            $wasDelivered = $oldStatus === 'delivered';
            $locked = $this->lockStockRows($store, $order->items, $validated['items']);
            $stockBefore = $this->stock->snapshot($locked); // stock history: the net change is recorded in step 10 (last)

            if ($productErrors = $this->validateOrderProducts($store, $validated['items'], $order, $locked)) {
                $this->refuse($productErrors, reset($productErrors));
            }

            // Resolve customer — either reuse existing or create new on the fly.
            // C1: read through THIS store, once; the same row is used for the coupon, stats and auto-coupons.
            // C2: the order (re-read under its lock) may keep its own customer even if that customer was deleted.
            $customer = $this->storeCustomer($store, $validated['customer_id'] ?? null, $order);
            if (!$customer && !empty($validated['new_customer'])) {
                $customer = $this->createQuickAddCustomer($store, $validated['new_customer']['name'], $quickAddWhatsapp); // H4
            }
            $customerId = $customer?->id;

            // Stock check (skip if cancelled — those don't reserve stock); lines of the same item are summed.
            // What a delivered order already took counts as available: it is put back before the new lines apply.
            // M6: against what is available after the units OTHER Confirmed orders reserve (this order's own reservation
            // is never counted against it). Quantities the edit does not add are never refused - an over-promised order
            // stays editable - unless the edit makes the order claim stock anew (a draft / cancelled order confirmed or
            // delivered, or a cancelled one made a draft again): then everything is checked. A delivery still needs the
            // units on hand.
            if ($validated['status'] !== 'cancelled') {
                $saved = $this->stockTotals($order->items, $locked);
                $alreadyDelivered = $wasDelivered ? $saved : [];
                $kept = $this->claimsStockAnew($oldStatus, $validated['status']) ? [] : $saved;
                $reserved = $this->reservedByOtherOrders($store, $locked, $order->id);
                if ($stockErrors = $this->checkStockAvailability($validated['items'], $locked, $alreadyDelivered, $reserved, $kept,
                    $validated['status'] === 'delivered')) {
                    $this->refuse($stockErrors, reset($stockErrors)); // H3: the first stock message in the top banner too
                }
            }

            // 1. Revert stock if order was delivered (so we can recompute against new items)
            $skippedOnRevert = $wasDelivered ? $this->moveStock($order->items, $locked, false) : 0;

            // 2. Release any previously-redeemed coupon issuance for this order (row locked).
            //    N10: unless the edit KEEPS the order's own coupon - then its issuance (if the coupon still exists) is only
            //    locked here, where every flow locks issuances, and nothing is written: the coupon stays redeemed by this
            //    order (same used_at, same counter) and no other issuance of the customer is touched.
            $keepsCoupon = $this->keepsOrderCoupon($order, $validated['coupon_code'] ?? null, $customerId);
            $previousIssuance = $this->lockIssuanceUsedBy($order);
            // M1: saved as cancelled, the order holds no coupon - its copy is released even when the coupon is kept (the order
            // keeps the code and the saved terms as a record)
            $cancelledNow = $validated['status'] === 'cancelled';
            if ($previousIssuance && (!$keepsCoupon || $cancelledNow)) {
                $previousIssuance->coupon->decrement('times_redeemed');
                $previousIssuance->update(['used_at' => null, 'used_order_id' => null]);
            }
            // M1: a cancelled order made active again with its coupon takes a copy back (or the save is refused)
            $takenBack = ($keepsCoupon && $oldStatus === 'cancelled' && !$cancelledNow && !$previousIssuance)
                ? $this->lockCouponToTakeBack($store, $order, $customerId) : null;

            // 3. Recompute line totals from new items
            $subtotal = 0;
            $processedItems = [];
            foreach ($validated['items'] as $item) {
                $lineSubtotal = $item['qty'] * $item['unit_price'];
                $lineDiscountAmount = 0;
                if (!empty($item['line_discount_value']) && $item['line_discount_value'] > 0) {
                    $lineDiscountAmount = ($item['line_discount_type'] ?? 'flat') === 'percent'
                        ? $lineSubtotal * ($item['line_discount_value'] / 100)
                        : $item['line_discount_value'];
                }
                $lineTotal = $lineSubtotal - $lineDiscountAmount;
                $subtotal += $lineTotal;
                $processedItems[] = [
                    ...$item,
                    'line_discount_amount' => round($lineDiscountAmount, 2),
                    'line_total' => DiscountLimits::money($lineTotal), // H1: rounded as before, never -0.0
                ];
            }

            // 4. Apply coupon (or fall back to manual order discount)
            $orderDiscountAmount = 0;
            $discountType = $validated['discount_type'] ?? null;
            $discountValue = $validated['discount_value'] ?? 0;
            $newIssuance = null;

            if ($keepsCoupon) {
                // N10: the coupon the order was placed with stays on the terms it was redeemed on (saved on the order),
                // applied to the edited subtotal - whatever has happened to the coupon since (a new value or type, a new
                // code, deactivated, deleted, a higher minimum, its issuance expired) is not looked at
                $discountType = $order->discount_type;
                $discountValue = $order->discount_value;
                $orderDiscountAmount = $coupons->discountOnTerms($discountType, (float) $discountValue, $subtotal);
            } elseif (!empty($validated['coupon_code'])) {
                // Locked: two orders can't redeem the same single-use issuance (Issue #5)
                $newIssuance = $customer
                    ? $coupons->lockValidIssuance($store, $customer, $validated['coupon_code'])
                    : null;
                if (!$newIssuance) {
                    $this->refuse(['coupon_code' => 'This coupon is invalid, expired, or not issued to this customer.']);
                }
                $coupon = $newIssuance->coupon;
                if ((float) $coupon->min_order_value > $subtotal) {
                    $this->refuse(['coupon_code' => "Order subtotal must be at least ₹{$coupon->min_order_value} to use this coupon."]);
                }
                $orderDiscountAmount = $coupons->calculateDiscount($coupon, $subtotal);
                $discountType = $coupon->discount_type;
                $discountValue = $coupon->discount_value;
            } elseif (!empty($validated['discount_value']) && $validated['discount_value'] > 0) {
                $orderDiscountAmount = $discountType === 'percent'
                    ? $subtotal * ($discountValue / 100)
                    : $discountValue;
            }

            // M2: an edit keeps the order's historical GST - the "prices include tax" mode it was saved with (not the
            // store's current setting) and, for each line already on the order, the GST rate that line was saved with.
            // A line added in this edit, or whose product / variant was replaced, takes the product's current rate.
            $pricesIncludeTax = (bool) $order->prices_include_tax;
            // H2: GST on the amount after the order discount / coupon
            [$processedItems, $taxTotal] = $this->applyLineTaxes($processedItems, $pricesIncludeTax,
                $this->savedLineTaxRates($order->items, $processedItems), (float) $orderDiscountAmount);

            $shippingCost = round((float) ($validated['shipping_cost'] ?? 0), 2);
            $total = ($pricesIncludeTax
                ? $subtotal - $orderDiscountAmount
                : $subtotal + $taxTotal - $orderDiscountAmount) + $shippingCost;

            // L3: every amount this order writes must fit its column - checked on exactly the values written below (no
            // query); a refusal rolls back the stock put back and the coupon released above, like a coupon refusal
            $savedSubtotal = DiscountLimits::money($subtotal); // H1: never -0.0
            $savedDiscount = DiscountLimits::money($orderDiscountAmount); // H1: never -0.0
            $savedTotal = round(max(0, $total), 2);
            $this->refuseAmountsOverCapacity($processedItems, ['subtotal' => $savedSubtotal, 'discount_value' => $discountValue,
                'discount_amount' => $savedDiscount, 'tax_total' => $taxTotal, 'shipping_cost' => $shippingCost, 'total' => $savedTotal]);

            // 5. Update order header
            $previousCustomerId = $order->customer_id;
            $order->update([
                'customer_id' => $customerId,
                'sales_user_id' => $validated['sales_user_id'],
                'order_date' => $validated['order_date'],
                'subtotal' => $savedSubtotal,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $savedDiscount,
                'tax_total' => $taxTotal,
                'prices_include_tax' => $pricesIncludeTax,
                'shipping_cost' => $shippingCost,
                'total' => $savedTotal,
                'payment_method' => $validated['payment_method'],
                'payment_status' => $validated['payment_status'],
                'status' => $validated['status'],
                'notes' => $validated['notes'] ?? null,
                // N10: a kept coupon keeps the code the order saved (even if the coupon was renamed or deleted since)
                'coupon_code' => $keepsCoupon ? $order->coupon_code : ($newIssuance ? $newIssuance->coupon->code : null),
            ]);

            // 6. Replace items. Cost snapshots: a line identical to one already on the order keeps
            //    that line's snapshot (NULL on old orders stays NULL); new or edited lines take the
            //    current product / variant cost.
            $unitCosts = $this->editedOrderUnitCosts($order->items()->get(), $processedItems);
            $order->items()->delete();
            foreach ($processedItems as $i => $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'store_id' => $store->id,
                    'product_id' => $item['product_id'],
                    'variant_id' => $item['variant_id'] ?? null,
                    'qty' => $item['qty'],
                    'unit_price' => $item['unit_price'],
                    'unit_cost' => $unitCosts[$i],
                    'line_discount_type' => $item['line_discount_type'] ?? null,
                    'line_discount_value' => $item['line_discount_value'] ?? 0,
                    'line_discount_amount' => $item['line_discount_amount'],
                    'line_total' => $item['line_total'],
                    'tax_rate' => $item['tax_rate'],
                    'tax_amount' => $item['tax_amount'],
                ]);
            }

            // 7. Mark new coupon as redeemed - M1: not on an order saved as cancelled (it holds no coupon; the code stays on
            //    it as a record); a cancelled order made active again redeems the copy it took back
            if ($newIssuance && !$cancelledNow) {
                $coupons->redeem($newIssuance, $order->id);
            }
            if ($takenBack) {
                $coupons->redeem($takenBack, $order->id);
            }

            // 8. Apply stock decrement if order is now delivered (on the locked rows)
            $stockSkipped = $validated['status'] === 'delivered' ? $this->moveStock($processedItems, $locked, true) : 0;

            // 9. Customer stats + auto-issue on first delivery (C1: only customers of THIS store - an order saved
            //    before C1 may have pointed at another store's customer; that previous customer is never written.
            //    C2: a deleted customer's stats stay accurate (reports read their type), but they get no auto-coupon.)
            $customer->updateStats();
            if ($previousCustomerId && (int) $previousCustomerId !== (int) $customer->id) {
                $store->customers()->withTrashed()->find($previousCustomerId)?->updateStats();
            }
            if (!$wasDelivered && $validated['status'] === 'delivered' && !$customer->trashed()) {
                $coupons->autoIssueFor($customer->fresh());
            }

            // 10. Stock history, the LAST step of the transaction: only the NET change per stock row (D2) - a delivered
            //     order edited and still delivered records the difference, not the revert and the re-apply; nothing
            //     when the stock did not change.
            $isDelivered = $validated['status'] === 'delivered';
            if ($wasDelivered || $isDelivered) {
                $this->stock->recordChanges($locked, $stockBefore,
                    $wasDelivered && $isDelivered ? StockService::ORDER_EDIT : ($isDelivered ? StockService::SALE : StockService::SALE_REVERSAL),
                    ['order' => $order]);
            }

            // (a line skipped when reverting AND re-applying is still one line: report the larger count)
            return [$order, max($skippedOnRevert, $stockSkipped)];
        }, 3);

        return redirect()->route('orders.show', $order)->with('success', 'Order updated successfully.' . $this->stockSkippedNote($skippedLines));
    }

    public function quickUpdate(Request $request, Store $store, Order $order, CouponService $coupons)
    {
        try {
            $validated = $request->validate([
                'status' => 'required|in:draft,confirmed,delivered,cancelled',
                'payment_status' => 'required|in:paid,pending,partial',
                'payment_method' => 'required|in:cash,upi,bank_transfer,card',
                'notes' => 'nullable|string|max:' . OrderAmountLimits::NOTES_MAX, // L3: characters (Hindi included)
                'order_version' => 'nullable|string|max:64', // M3: the version the order page was opened with
            ], ['notes.max' => OrderAmountLimits::NOTES_TOO_LONG]);
        } catch (ValidationException $e) {
            // L3: the order page shows the top banner only - the notes message is shown there as well
            if ($e->validator->errors()->has('notes')) {
                $request->session()->flash('error', $e->validator->errors()->first('notes'));
            }
            throw $e;
        }
        // M3: the version is checked, not saved
        $openedVersion = $validated['order_version'] ?? null;
        unset($validated['order_version']);

        // Issue #5: ONE transaction. The order row is locked and re-read first: its status decides whether stock
        // moves, so two simultaneous status changes can't both move it. Then its products / variants are locked.
        $stockSkipped = DB::transaction(function () use ($store, $order, $validated, $coupons, $openedVersion) {
            $order = $this->lockOrder($store, $order);
            if (!$order) {
                abort(404);
            }
            // M3: the order page sends back the status, payment and notes it shows - refused if the order changed since
            // it was opened (checked under the lock, before anything is written)
            $this->refuseStaleOrderPage($order, $openedVersion);
            // M5: the new status must be allowed from the status as it is now (under the lock), before anything is written
            $this->refuseBlockedStatusChange($order, $validated['status']);

            $oldStatus = $order->status;
            $delivering = $oldStatus !== 'delivered' && $validated['status'] === 'delivered';
            $undoing = $oldStatus === 'delivered' && $validated['status'] !== 'delivered';
            // M6: a draft or cancelled order becoming Confirmed or Delivered (or a cancelled one a Draft again) claims stock
            // anew: its stock rows are locked and it must fit what is available after OTHER Confirmed orders' reservations.
            // Undoing a delivery needs no check (the units go back and are reserved again); cancelling / going back to Draft
            // releases the reservation.
            $claiming = $this->claimsStockAnew($oldStatus, $validated['status']);
            $locked = ($delivering || $undoing || $claiming) ? $this->lockStockRows($store, $order->items) : null;

            if ($claiming && ($stockErrors = $this->checkStockAvailability($order->items->all(), $locked, [],
                    $this->reservedByOtherOrders($store, $locked, $order->id), [], $delivering))) {
                $this->refuse([], $this->claimRefusal($validated['status']) . $this->joinStockMessages($stockErrors));
            }
            // Delivering a confirmed order uses its own reservation: it needs the units on hand, like before (lines summed)
            if (!$claiming && $delivering && ($stockErrors = $this->checkStockAvailability($order->items->all(), $locked))) {
                $this->refuse([], "Can't mark this order as delivered — not enough stock: " . $this->joinStockMessages($stockErrors));
            }

            // M1: a cancelled order holds no coupon - cancelling releases the copy it redeemed (the order keeps the code and
            // discount as a record); making it active again takes a copy back, or is refused. An order cancelled before this
            // rule that still holds its copy keeps it.
            $cancelling = $oldStatus !== 'cancelled' && $validated['status'] === 'cancelled';
            $reactivating = $oldStatus === 'cancelled' && $validated['status'] !== 'cancelled';
            $heldCoupon = ($cancelling || $reactivating) ? $this->lockIssuanceUsedBy($order) : null;
            $takenBack = ($reactivating && !$heldCoupon) ? $this->lockCouponToTakeBack($store, $order, $order->customer_id) : null;

            $order->update($validated);

            if ($cancelling) {
                $this->releaseOrderCoupon($heldCoupon);
            }
            if ($takenBack) {
                $coupons->redeem($takenBack, $order->id);
            }

            // Forward stock decrement on first delivery / reverse it when undoing a delivery (on the locked rows)
            $stockSkipped = 0;
            $stockBefore = null;
            if ($delivering || $undoing) {
                $stockBefore = $this->stock->snapshot($locked);
                $stockSkipped = $this->moveStock($order->items, $locked, $delivering);
            }

            // C1: stats and auto-coupons only for a customer of THIS store (an order saved before C1 may point at
            // another store's customer: that customer is never written). C2: a deleted customer's stats stay
            // accurate, but a deleted customer never receives an auto-coupon.
            $customer = $store->customers()->withTrashed()->find($order->customer_id);
            if ($customer) {
                $customer->updateStats();
                if ($delivering && !$customer->trashed()) {
                    $coupons->autoIssueFor($customer->fresh());
                }
            }

            // Stock history: the LAST step of the transaction (after customer stats and coupons)
            if ($stockBefore !== null) {
                $this->stock->recordChanges($locked, $stockBefore, $delivering ? StockService::SALE : StockService::SALE_REVERSAL, ['order' => $order]);
            }

            return $stockSkipped;
        }, 3);

        return back()->with('success', 'Order updated.' . $this->stockSkippedNote($stockSkipped));
    }

    public function duplicate(Store $store, Order $order)
    {
        $order->load('items.product');

        // The copy is a new order, so it may only contain this store's Active products.
        $unavailable = $order->items
            ->filter(fn ($item) => !$item->product || (int) $item->product->store_id !== (int) $store->id
                || $item->product->trashed() || $item->product->status !== 'active')
            ->map(fn ($item) => $item->product?->name ?? 'a removed product')
            ->unique();
        if ($unavailable->isNotEmpty()) {
            return back()->with('error', "This order can't be duplicated: it contains products that are archived or not active ("
                . $unavailable->implode(', ') . ').');
        }

        // C1: the copy keeps the customer, so it must be one of this store's (an order saved before C1 may not be)
        if (!$store->customers()->whereKey($order->customer_id)->exists()) {
            return back()->with('error', "This order can't be duplicated: its customer is not available in this store.");
        }

        // Issue #5: one transaction; the store row is locked first, so order numbers are generated one at a time
        $copy = DB::transaction(function () use ($store, $order) {
            $this->lockStoreRow($store);

            // M2 (approved follow-up): the copy is a NEW order, so it takes today's GST - each product's current rate
            // and the store's current "prices include tax" setting - while the original keeps its historical values.
            // Prices, quantities, discounts and shipping are copied as before; the total follows the new tax.
            $pricesIncludeTax = $store->getSetting('prices_include_tax') === '1';
            [$taxedLines, $taxTotal] = $this->applyLineTaxes(
                $order->items->map(fn ($item) => ['product_id' => $item->product_id, 'line_total' => $item->line_total])->all(),
                $pricesIncludeTax,
                [],
                (float) $order->discount_amount // H2: the copied order discount comes off before GST, as on any order
            );
            $subtotal = (float) $order->subtotal;
            $total = ($pricesIncludeTax
                ? $subtotal - (float) $order->discount_amount
                : $subtotal + $taxTotal - (float) $order->discount_amount) + (float) $order->shipping_cost;

            $copy = $store->orders()->create([
                'order_number' => Order::generateOrderNumber($store->id),
                'customer_id' => $order->customer_id,
                'order_date' => now()->toDateString(),
                'subtotal' => $order->subtotal,
                'discount_type' => $order->discount_type,
                'discount_value' => $order->discount_value,
                'discount_amount' => $order->discount_amount,
                'tax_total' => $taxTotal,
                'prices_include_tax' => $pricesIncludeTax,
                'shipping_cost' => $order->shipping_cost,
                'total' => round(max(0, $total), 2),
                'payment_method' => $order->payment_method,
                'payment_status' => 'pending',
                'status' => 'draft',
                'notes' => $order->notes,
                'coupon_code' => null,
            ]);

            // The copy is a new order: snapshot today's costs, not the original order's
            $unitCosts = OrderItem::currentUnitCosts(
                $order->items->map(fn ($item) => ['product_id' => $item->product_id, 'variant_id' => $item->variant_id])->all()
            );

            foreach ($order->items as $i => $item) {
                OrderItem::create([
                    'order_id' => $copy->id,
                    'store_id' => $store->id,
                    'product_id' => $item->product_id,
                    'variant_id' => $item->variant_id,
                    'qty' => $item->qty,
                    'unit_price' => $item->unit_price,
                    'unit_cost' => $unitCosts[$i],
                    'line_discount_type' => $item->line_discount_type,
                    'line_discount_value' => $item->line_discount_value,
                    'line_discount_amount' => $item->line_discount_amount,
                    'line_total' => $item->line_total,
                    'tax_rate' => $taxedLines[$i]['tax_rate'],
                    'tax_amount' => $taxedLines[$i]['tax_amount'],
                ]);
            }

            return $copy;
        }, 3);

        return redirect()->route('orders.edit', $copy)->with('success', 'Order duplicated as draft. Edit and save to confirm.');
    }

    public function destroy(Store $store, Order $order)
    {
        // Issue #5: ONE transaction; the order row is locked and re-read first. If a concurrent request deleted
        // it after this one loaded it, there is nothing left to do: same "Order deleted." answer, nothing changed.
        $stockSkipped = DB::transaction(function () use ($store, $order) {
            $order = $this->lockOrder($store, $order);
            if (!$order) {
                return 0;
            }

            $customerId = $order->customer_id;

            // Revert stock if the order had decremented it (on the locked rows)
            $stockSkipped = 0;
            $locked = null;
            $stockBefore = [];
            if ($order->status === 'delivered') {
                $locked = $this->lockStockRows($store, $order->items);
                $stockBefore = $this->stock->snapshot($locked);
                $stockSkipped = $this->moveStock($order->items, $locked, false);
            }

            // Release any coupon that was redeemed against this order (row locked)
            $issuance = $this->lockIssuanceUsedBy($order);
            if ($issuance) {
                $issuance->coupon->decrement('times_redeemed');
                $issuance->update(['used_at' => null, 'used_order_id' => null]);
            }

            // M4: soft delete - the order and its lines stay in the database, hidden everywhere in the app; its number is
            // never given again (Order::generateOrderNumber)
            $order->delete();

            // M4: its stock history rows lose the order link and keep its number - exactly what orders' ON DELETE SET NULL
            // did when the row was removed - so the history shows them as "(order deleted)" as before. (A plain query: the
            // ledger model refuses updates; this changes no quantity, only the link to an order the app no longer shows.)
            DB::table('stock_movements')->where('order_id', $order->id)->update(['order_id' => null]);

            // C1: only a customer of THIS store is recomputed (never another store's customer of a pre-C1 order);
            // C2: including a deleted one, so their stats stay accurate
            $customer = $store->customers()->withTrashed()->find($customerId);
            if ($customer) $customer->updateStats();

            // Stock history: the LAST step of the transaction (after the coupon, the order delete and the customer
            // stats). The order is deleted by now, so the reversal keeps the order NUMBER as its reference and its
            // order_id is NULL - the same state the order's earlier rows were just given.
            if ($locked !== null) {
                $this->stock->recordChanges($locked, $stockBefore, StockService::SALE_REVERSAL, ['reference' => $order->order_number]);
            }

            return $stockSkipped;
        }, 3);

        return redirect()->route('orders.index')->with('success', 'Order deleted.' . $this->stockSkippedNote($stockSkipped));
    }

    public function sendInvoice(Store $store, Order $order)
    {
        $order->update(['invoice_sent' => true]);
        return back()->with('success', 'Invoice marked as sent.');
    }

    public function invoicePdf(Request $request, Store $store, Order $order)
    {
        $order->load('customer', 'items.product', 'items.variant');
        $settings = collect($store->settings)->pluck('value', 'key');

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('invoices.pdf', [
            'order' => $order,
            'settings' => $settings,
        ])->setPaper('a4');

        $filename = "Invoice-{$order->order_number}.pdf";

        if ($request->query('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    /**
     * C1: the order's customer must be a customer of THIS store. An id of another store (another organization or a
     * sibling store) fails exactly like an id that doesn't exist (see customerMessages()).
     * C2: and an active (not deleted) one - Rule::exists reads the table directly, so soft deletes are checked here.
     * When editing, the order may keep its OWN customer even if that customer has since been deleted; any other
     * deleted customer fails like an id that doesn't exist.
     */
    private function customerRule(Store $store, ?Order $order = null): array
    {
        $exists = Rule::exists('customers', 'id')->where('store_id', $store->id);
        $exists = $order
            ? $exists->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('id', $order->customer_id))
            : $exists->whereNull('deleted_at');

        return ['nullable', 'integer', $exists];
    }

    /** C1: one message for every customer_id failure, so nothing reveals whether an id exists in another store. */
    private function customerMessages(): array
    {
        return [
            'customer_id.integer' => self::CUSTOMER_UNAVAILABLE,
            'customer_id.exists' => self::CUSTOMER_UNAVAILABLE,
        ];
    }

    /**
     * H3: readable messages when an order has no customer (none chosen, or the chosen one cleared) or an incomplete
     * quick-add customer. Messages only - the new_customer.* rules are unchanged.
     */
    private function quickAddMessages(): array
    {
        return [
            'new_customer.name.required_without' => "Enter the new customer's name.",
            'new_customer.whatsapp.required_without' => "Enter the new customer's WhatsApp number.",
        ];
    }

    /**
     * C1: the order's existing customer, read through THIS store inside the order transaction - a plain read, no row
     * lock, so the lock order is unchanged. Null when no id was given (a quick-add customer is created instead).
     * An id that is not this store's customer (e.g. deleted after validation) is refused with the validation message.
     * C2: deleted customers are excluded, except the edited order's OWN customer ($order: re-read under its lock).
     */
    private function storeCustomer(Store $store, $customerId, ?Order $order = null): ?Customer
    {
        if (!$customerId) {
            return null;
        }

        $query = $store->customers();
        if ($order && (int) $customerId === (int) $order->customer_id) {
            $query->withTrashed();
        }

        return $query->whereKey($customerId)->first()
            ?? $this->refuse(['customer_id' => self::CUSTOMER_UNAVAILABLE]);
    }

    /**
     * H1: refuses the request (field errors, like any validation error) when a line discount is over 100 % or over its
     * line amount, or a manual order discount is over 100 % or over the subtotal - see App\Support\DiscountLimits. Called
     * right after validate(), so a refused order touches nothing: no query, no lock, no write.
     */
    private function refuseDiscountsOverTheLimit(array $validated): void
    {
        $errors = DiscountLimits::errors($validated['items'], $validated['discount_type'] ?? null,
            $validated['discount_value'] ?? null, $validated['coupon_code'] ?? null);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * L3: refuses the order from inside its transaction - like a stock or coupon refusal, rolling back everything this
     * request already wrote - when an amount it is about to write doesn't fit its MySQL column (see
     * App\Support\OrderAmountLimits): the message under the line or in the list near Save, the first one also in the top
     * banner. Pure arithmetic on the values to be written: no query.
     */
    private function refuseAmountsOverCapacity(array $lines, array $order): void
    {
        if ($refusal = OrderAmountLimits::capacityRefusal($lines, $order)) {
            $this->refuse($refusal['errors'], $refusal['banner']);
        }
    }

    /**
     * H4: the normalised WhatsApp number of the order's quick-add customer - only when no existing customer was chosen
     * (a chosen customer wins, as before) - checked before any transaction or lock: it must be valid ("+" and 8-15
     * digits) and not already used by one of THIS store's active customers (another store's or a deleted customer's
     * number is fine). Refuses with a field error otherwise. Null when the order has no quick-add customer.
     */
    private function quickAddWhatsapp(Store $store, array $validated): ?string
    {
        if (!empty($validated['customer_id']) || empty($validated['new_customer'])) {
            return null;
        }

        $number = Customer::normalizeWhatsapp($validated['new_customer']['whatsapp'] ?? '');
        if (!WhatsappNumber::isValid($number)) {
            throw ValidationException::withMessages(['new_customer.whatsapp' => WhatsappNumber::INVALID]);
        }

        $existing = $store->customers()->where('whatsapp', $number)->value('name');
        if ($existing !== null) {
            throw ValidationException::withMessages(['new_customer.whatsapp' => WhatsappNumber::alreadyBelongsTo($existing)]);
        }

        return $number;
    }

    /**
     * H4: creates the quick-add customer inside the order transaction (same place as before, no extra lock). If a
     * simultaneous request saved an active customer with the same number since quickAddWhatsapp() checked it, the
     * unique index refuses the insert: the order is refused with the same field error and everything rolls back,
     * instead of a database error.
     */
    private function createQuickAddCustomer(Store $store, string $name, string $whatsapp): Customer
    {
        try {
            return $store->customers()->create(['name' => $name, 'whatsapp' => $whatsapp]);
        } catch (UniqueConstraintViolationException) {
            $this->refuse(['new_customer.whatsapp' => WhatsappNumber::alreadyBelongsTo(
                $store->customers()->where('whatsapp', $whatsapp)->value('name')
            )]);
        }
    }

    /**
     * Every order line must use a product of THIS store, and a chosen variant must belong to the
     * same store and to that product, so an order can never read or move another store's stock.
     * A new line needs an Active product (not Draft, not archived). When editing, a line that is
     * already saved on the order (same product + variant) may keep a product that has since become
     * Draft or been archived, so historical orders stay editable.
     * Returns ['items.{idx}.product_id|variant_id' => 'message']; empty if all OK.
     */
    private function validateOrderProducts(Store $store, array $items, ?Order $existingOrder = null, ?array $locked = null): array
    {
        // $locked (Issue #5): the rows lockStockRows() locked, and $existingOrder re-read under its lock - the same
        // checks run again inside the transaction on the locked rows (a product archived meanwhile is caught).
        $products = $locked['products'] ?? Product::withTrashed()
            ->whereIn('id', array_map('intval', array_column($items, 'product_id')))
            ->get()->keyBy('id');
        $variantIds = array_map('intval', array_filter(array_column($items, 'variant_id')));
        $variants = $locked['variants'] ?? ($variantIds ? ProductVariant::whereIn('id', $variantIds)->get()->keyBy('id') : collect());

        // How many lines of each product + variant the order already has: each saved line can cover ONE
        // submitted line, so an extra line of the same (now draft / archived / variant-less) product is new.
        $savedLines = [];
        if ($existingOrder) {
            $lines = $locked !== null ? $existingOrder->items : $existingOrder->items()->get(['product_id', 'variant_id']);
            foreach ($lines as $line) {
                $key = $line->product_id . '-' . ($line->variant_id ?? '');
                $savedLines[$key] = ($savedLines[$key] ?? 0) + 1;
            }
        }

        $errors = [];
        foreach ($items as $idx => $item) {
            $product = $products->get((int) $item['product_id']);
            if (!$product || (int) $product->store_id !== (int) $store->id) {
                // Same message for unknown ids and other stores' products: nothing about another store is revealed
                $errors["items.{$idx}.product_id"] = 'The selected product is not available in this store.';
                continue;
            }

            $variantId = !empty($item['variant_id']) ? (int) $item['variant_id'] : null;
            if ($variantId) {
                $variant = $variants->get($variantId);
                if (!$variant || (int) $variant->store_id !== (int) $store->id || (int) $variant->product_id !== (int) $product->id) {
                    $errors["items.{$idx}.variant_id"] = "The selected variant does not belong to {$product->name}.";
                    continue;
                }
            }

            $lineKey = $product->id . '-' . ($variantId ?? '');
            $alreadyOnOrder = ($savedLines[$lineKey] ?? 0) > 0;
            if ($alreadyOnOrder) {
                $savedLines[$lineKey]--;
            }
            if (!$alreadyOnOrder && ($product->trashed() || $product->status !== 'active')) {
                $errors["items.{$idx}.product_id"] = $product->trashed()
                    ? "{$product->name} has been archived and can't be added to an order."
                    : "{$product->name} is a draft product. Make it Active before adding it to an order.";
                continue;
            }

            // A variable product's stock lives on its variants, so a new line must name one. An old saved
            // line without a variant (e.g. the product was simple when sold) stays editable as it is.
            if (!$variantId && !$alreadyOnOrder && $product->type === 'variable') {
                $errors["items.{$idx}.variant_id"] = "Choose a variant of {$product->name}.";
            }
        }

        return $errors;
    }

    /**
     * Appended to the success message when stock moves skipped lines of a variable product that have
     * no variant (old lines: never added or taken from the product's unused parent stock).
     */
    private function stockSkippedNote(int $lines): string
    {
        if ($lines <= 0) {
            return '';
        }

        return $lines === 1
            ? " Stock for 1 line wasn't adjusted because it has no variant."
            : " Stock for {$lines} lines wasn't adjusted because they have no variant.";
    }

    /**
     * Check that each item has enough stock, on the rows locked by lockStockRows() (Issue #5).
     * Quantities of the same variant (or the same simple product) are summed over all lines before comparing,
     * and an over-requested item's message is put on every one of its lines. $alreadyDelivered: what this order
     * already took (an edit of a delivered order, keyed like stockKey()) counts as available, since it is put
     * back before the new lines are applied. Lines of a variable product without a variant are skipped (they
     * never move stock); archived products on an edited order are still checked (they are locked too).
     * Orders audit M6:
     *  - $reserved (reservedByOtherOrders()): the units OTHER Confirmed orders reserve - what is available is the stock on
     *    hand less those;
     *  - $kept: the quantities the order already held (an edit that does not make it claim stock anew, keyed like
     *    stockKey()) - up to them nothing is refused for the reservations, so an over-promised order stays editable;
     *  - $delivering: the order is being delivered - quantities it keeps still need the units on hand.
     * Returns ['items.{idx}.qty' => 'message'] map; empty if all OK.
     */
    private function checkStockAvailability(array $items, array $locked, array $alreadyDelivered = [], array $reserved = [],
        array $kept = [], bool $delivering = false): array
    {
        $requested = [];
        $linesByKey = [];
        foreach ($items as $idx => $item) {
            if ($key = $this->stockKey($item, $locked)) {
                $requested[$key] = ($requested[$key] ?? 0) + (int) $item['qty'];
                $linesByKey[$key][] = $idx;
            }
        }

        $errors = [];
        foreach ($requested as $key => $qty) {
            $isVariant = str_starts_with($key, 'v:');
            $row = $isVariant ? $locked['variants']->get((int) substr($key, 2)) : $locked['products']->get((int) substr($key, 2));
            $onHand = (int) $row->stock_qty + ($alreadyDelivered[$key] ?? 0);
            $reservedHere = (int) ($reserved[$key] ?? 0);

            if ($qty <= (int) ($kept[$key] ?? 0)) {
                // M6: no more than the order already held - only a delivery needs the units on hand
                if (!$delivering || $qty <= $onHand) {
                    continue;
                }
                $reservedHere = 0;
            } elseif ($qty <= $onHand - $reservedHere) {
                continue;
            }

            if ($isVariant) {
                $label = $row->getAttributeLabel() ?: '';
                $name = ($row->product?->name ?: 'this variant') . ($label ? " ({$label})" : '');
            } else {
                $name = $row->name;
            }
            $message = $this->stockShortageMessage($name, $onHand, $reservedHere);
            foreach ($linesByKey[$key] as $idx) {
                $errors["items.{$idx}.qty"] = $message;
            }
        }
        return $errors;
    }

    /**
     * The reason an item is short. Without reservations (or with nothing on hand) the messages are the ones the order
     * form always showed; Orders audit M6: when other Confirmed orders reserve units, the message says so.
     */
    private function stockShortageMessage(string $name, int $onHand, int $reserved): string
    {
        if ($onHand <= 0) {
            return "Out of stock: {$name}";
        }
        if ($reserved <= 0) {
            return "Only {$onHand} in stock for {$name}";
        }
        $available = $onHand - $reserved;

        return $available > 0
            ? "Only {$available} available for {$name}: {$reserved} of the {$onHand} in stock are reserved for confirmed orders."
            : "None available for {$name}: all {$onHand} in stock are reserved for confirmed orders.";
    }

    /** The stock messages of a refused status change, one sentence (each item once). */
    private function joinStockMessages(array $stockErrors): string
    {
        return implode('; ', array_map(fn (string $m) => rtrim($m, '.'), array_unique(array_values($stockErrors)))) . '.';
    }

    /**
     * Orders audit M6: whether saving an order with $new (coming from $old; null = a new order) makes it claim stock it did
     * not hold: a new order, a draft becoming Confirmed or Delivered, or a cancelled order becoming active again (a Draft is
     * checked against what is available, though it reserves nothing). A confirmed or delivered order already holds its
     * units; cancelling claims nothing.
     */
    private function claimsStockAnew(?string $old, string $new): bool
    {
        if ($new === 'cancelled') {
            return false;
        }

        return $old === null || $old === 'cancelled' || ($old === 'draft' && $new !== 'draft');
    }

    /** Orders audit M6: the banner of a status change refused for stock (delivered: the wording used before). */
    private function claimRefusal(string $status): string
    {
        return match ($status) {
            'delivered' => "Can't mark this order as delivered — not enough stock: ",
            'confirmed' => "Can't mark this order as confirmed — not enough stock available: ",
            default => "Can't make this order a draft again — not enough stock available: ",
        };
    }

    /**
     * Orders audit M6 (Option B, no schema change): the units this store's other CONFIRMED orders reserve on these LOCKED
     * stock rows, keyed like stockKey() (lines of the same item summed). Drafts, cancelled, delivered and deleted orders
     * reserve nothing; $exceptOrderId's own reservation is never counted against it.
     * Concurrency: read right after lockStockRows(). Every flow that adds a reservation (create, edit, a change to Confirmed,
     * undoing a delivery) locks the same stock rows first and keeps them locked until it commits, and no order transaction
     * runs a plain read before its stock-row locks - so on MySQL (REPEATABLE READ) this read's snapshot starts after those
     * locks are held and includes every order committed before them: two orders can't reserve the same units.
     */
    private function reservedByOtherOrders(Store $store, array $locked, ?int $exceptOrderId): array
    {
        $variantIds = $locked['variants']->keys()->all();
        $simpleIds = $locked['products']->filter(fn (Product $product) => $product->type !== 'variable')->keys()->all();
        if (!$variantIds && !$simpleIds) {
            return [];
        }

        return $this->reservationKeys($this->reservationsQuery($store, $exceptOrderId)
            ->where(fn ($q) => $q->whereIn('order_items.variant_id', $variantIds)
                ->orWhere(fn ($q) => $q->whereNull('order_items.variant_id')->whereIn('order_items.product_id', $simpleIds)))
            ->get());
    }

    /**
     * Orders audit M6: the units other Confirmed orders reserve, for the order form's stock hints (display only; the save
     * checks again under the locks). An edited order's own reservation is left out. Keyed like stockKey().
     */
    private function reservedStockForForm(Store $store, ?int $exceptOrderId): array
    {
        return $this->reservationKeys($this->reservationsQuery($store, $exceptOrderId)->get());
    }

    /** The quantities on this store's non-deleted Confirmed orders (except one), per variant / product. */
    private function reservationsQuery(Store $store, ?int $exceptOrderId)
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.store_id', $store->id)
            ->where('order_items.store_id', $store->id)
            ->where('orders.status', 'confirmed')
            ->whereNull('orders.deleted_at')
            ->when($exceptOrderId, fn ($q) => $q->where('orders.id', '!=', $exceptOrderId))
            ->groupBy('order_items.variant_id', 'order_items.product_id')
            ->select('order_items.variant_id', 'order_items.product_id', DB::raw('SUM(order_items.qty) as qty'));
    }

    /** Reservation rows -> ['v:{variant id}' | 'p:{product id}' => qty]. */
    private function reservationKeys(iterable $rows): array
    {
        $keys = [];
        foreach ($rows as $row) {
            $key = $row->variant_id ? 'v:' . (int) $row->variant_id : 'p:' . (int) $row->product_id;
            $keys[$key] = ($keys[$key] ?? 0) + (int) $row->qty;
        }

        return $keys;
    }

    /** The stock row an order line moves: 'v:{variant id}', 'p:{product id}' (simple product), or null (none). */
    private function stockKey($line, array $locked): ?string
    {
        $variantId = (int) data_get($line, 'variant_id');
        if ($variantId) {
            return $locked['variants']->has($variantId) ? 'v:' . $variantId : null;
        }
        $product = $locked['products']->get((int) data_get($line, 'product_id'));

        return $product && $product->type !== 'variable' ? 'p:' . $product->id : null;
    }

    /** Quantities per stock row (keyed like stockKey()) of the given order lines. */
    private function stockTotals(iterable $lines, array $locked): array
    {
        $totals = [];
        foreach ($lines as $line) {
            if ($key = $this->stockKey($line, $locked)) {
                $totals[$key] = ($totals[$key] ?? 0) + (int) data_get($line, 'qty');
            }
        }
        return $totals;
    }

    /**
     * Move stock for order lines on the LOCKED rows (Issue #5), with the same rules as before: a delivery takes
     * max(0, stock - qty), a return adds stock + qty. A variant line moves its variant; a line of a simple product
     * moves the product; a line of a variable product without a live variant is skipped (its parent stock is
     * unused, never touch it) and counted for the "wasn't adjusted" note. Returns the number of skipped lines.
     */
    private function moveStock(iterable $lines, array $locked, bool $deliver): int
    {
        $skipped = 0;
        foreach ($lines as $line) {
            $qty = (int) data_get($line, 'qty');
            $variantId = (int) data_get($line, 'variant_id');
            $variant = $variantId ? $locked['variants']->get($variantId) : null;
            $product = $locked['products']->get((int) data_get($line, 'product_id'));

            if ($variant) {
                $variant->stock_qty = $deliver ? max(0, $variant->stock_qty - $qty) : $variant->stock_qty + $qty;
                $variant->save();
            } elseif ($product && $product->type !== 'variable') {
                $product->stock_qty = $deliver ? max(0, $product->stock_qty - $qty) : $product->stock_qty + $qty;
                $product->save();
            } elseif ($product) {
                $skipped++;
            }
        }
        return $skipped;
    }

    /**
     * Lock the stock rows an order operation touches, in the order every stock flow uses (Issue #5): this store's
     * products in ascending id (archived ones too: old lines may use them), then its variants in ascending id.
     * Returns ['products' => keyed by id, 'variants' => keyed by id].
     */
    private function lockStockRows(Store $store, iterable ...$lineSets): array
    {
        $productIds = [];
        $variantIds = [];
        foreach ($lineSets as $lines) {
            foreach ($lines as $line) {
                if ($productId = (int) data_get($line, 'product_id')) $productIds[$productId] = $productId;
                if ($variantId = (int) data_get($line, 'variant_id')) $variantIds[$variantId] = $variantId;
            }
        }

        sort($productIds);
        sort($variantIds);

        $products = $productIds
            ? Product::withTrashed()->where('store_id', $store->id)->whereIn('id', $productIds)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id')
            : collect();
        $variants = $variantIds
            ? ProductVariant::where('store_id', $store->id)->whereIn('id', $variantIds)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id')
            : collect();

        return ['products' => $products, 'variants' => $variants];
    }

    /** The first lock of an order create / duplicate (Issue #5): order numbers are generated one at a time. */
    private function lockStoreRow(Store $store): void
    {
        Store::whereKey($store->id)->lockForUpdate()->first();
    }

    /**
     * The first lock of an order edit / status change / delete (Issue #5): the order and its lines re-read under
     * a row lock - the route's copy may be stale. Null when the order no longer exists.
     */
    private function lockOrder(Store $store, Order $order): ?Order
    {
        $locked = Order::where('store_id', $store->id)->whereKey($order->id)->lockForUpdate()->first();
        if ($locked) {
            $locked->setRelation('items', $locked->items()->orderBy('id')->lockForUpdate()->get());
        }

        return $locked;
    }

    /**
     * Orders audit M3: the version of the order a page shows - a fingerprint of everything a person can change on it (the
     * saved fields as stored, and its line ids: an edit re-creates the lines). Not updated_at or invoice_sent: sending the
     * invoice must not make an open page stale. The edit page and the order page carry it; a save sends it back.
     * The lines are the ones already loaded on $order (the lines the page shows; under lockOrder(), the locked lines), never
     * re-read: a lines-only edit committed in between would otherwise give the page the new version with the old lines
     * (M3 review Finding 1).
     */
    private function orderVersion(Order $order): string
    {
        $state = [];
        foreach (['customer_id', 'sales_user_id', 'order_date', 'status', 'payment_status', 'payment_method', 'subtotal', 'discount_type',
            'discount_value', 'discount_amount', 'tax_total', 'shipping_cost', 'total', 'notes', 'coupon_code', 'prices_include_tax'] as $field) {
            $value = $order->getRawOriginal($field);
            $state[$field] = $value === null ? null : (string) $value;
        }
        $state['lines'] = $order->items->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        return hash('sha256', json_encode($state));
    }

    /**
     * Orders audit M3: refuses a save from a page opened before someone else changed the order - its status, payment or
     * anything else - with nothing written. $order: re-read under its lock. No version sent (a page opened before this
     * check existed): nothing to compare, saved as before.
     */
    private function refuseStaleOrderPage(Order $order, ?string $openedVersion): void
    {
        if ($openedVersion !== null && $openedVersion !== '' && !hash_equals($this->orderVersion($order), $openedVersion)) {
            $this->refuse(['order_version' => self::STALE_ORDER_PAGE], self::STALE_ORDER_PAGE);
        }
    }

    /**
     * Orders audit M5: refuses a change of status the workflow does not allow (App\Support\OrderStatusTransitions:
     * Delivered -> Draft, Cancelled -> Delivered), with nothing written. $order: re-read under its lock, so the rule is
     * applied to the status as it is now, not as the page or the route last saw it.
     */
    private function refuseBlockedStatusChange(Order $order, string $newStatus): void
    {
        if ($message = OrderStatusTransitions::refusal($order->status, $newStatus)) {
            $this->refuse(['status' => $message], $message);
        }
    }

    /**
     * Orders N10: whether an edit KEEPS the order's own coupon - the submitted code is the order's saved coupon code
     * (ignoring case and surrounding spaces), the customer is unchanged, and the order holds the terms the coupon was
     * redeemed on (a saved discount type). A kept coupon is neither released, re-checked nor redeemed again, and keeps those
     * terms. A legacy order with a coupon code but no saved discount type is not "kept": as before, its coupon is released
     * and redeemed again on the coupon's current terms. Changing the customer is not keeping it (refused as before, unless
     * the new customer holds the coupon too). $order: re-read under its lock.
     */
    private function keepsOrderCoupon(Order $order, ?string $code, ?int $customerId): bool
    {
        $saved = strtoupper(trim((string) $order->coupon_code));

        return $saved !== ''
            && in_array($order->discount_type, ['flat', 'percent'], true)
            && strtoupper(trim((string) $code)) === $saved
            && (int) $customerId === (int) $order->customer_id;
    }

    /**
     * M1: a cancelled order holds no coupon. Releases the copy this order redeemed ($issuance, row locked), if any, for the
     * customer to use again; the order itself keeps its coupon code and discount as a record.
     */
    private function releaseOrderCoupon(?CouponIssuance $issuance): void
    {
        if ($issuance) {
            $issuance->coupon->decrement('times_redeemed');
            $issuance->update(['used_at' => null, 'used_order_id' => null]);
        }
    }

    /**
     * M1: making a cancelled order active again takes its coupon back - an unused copy of the same coupon held by the same
     * customer (the one expiring first), its row locked - even if it has expired or the coupon was deactivated since, as an
     * edit keeps them (N10); the order keeps its saved terms. Refused, with nothing changed, when no unused copy is left (it
     * was used on another order, or the coupon was deleted - its copies go with it). Null when the order has no coupon.
     */
    private function lockCouponToTakeBack(Store $store, Order $order, ?int $customerId): ?CouponIssuance
    {
        $code = strtoupper(trim((string) $order->coupon_code));
        if ($code === '') {
            return null;
        }
        $couponId = $store->coupons()->where('code', $code)->value('id');
        $issuance = ($couponId && $customerId)
            ? CouponIssuance::with('coupon')->where('coupon_id', $couponId)->where('customer_id', $customerId)->whereNull('used_at')
                ->orderBy('expires_at')->orderBy('id')->lockForUpdate()->first()
            : null;
        if (!$issuance) {
            $message = "This order can't be made active again with its coupon {$order->coupon_code}: the customer has no unused copy of it left "
                . '(it was used on another order, or the coupon was deleted). Remove the coupon from the order, or keep it cancelled.';
            $this->refuse(['coupon_code' => $message], $message);
        }

        return $issuance;
    }

    /** The coupon issuance this order redeemed, its row locked (Issue #5); null if none. */
    private function lockIssuanceUsedBy(Order $order): ?CouponIssuance
    {
        $id = CouponIssuance::where('used_order_id', $order->id)->value('id');

        return $id ? CouponIssuance::with('coupon')->whereKey($id)->lockForUpdate()->first() : null;
    }

    /**
     * Refuse from inside an order transaction (Issue #5): throws the same redirect these refusals always
     * returned - back with the errors and the submitted input, plus the `error` flash where one is given - so
     * DB::transaction rolls back everything this request already wrote. Not a concurrency error: never retried.
     */
    private function refuse(array $errors = [], ?string $flash = null): never
    {
        $response = back();
        if ($errors) {
            $response = $response->withErrors($errors)->withInput();
        }
        if ($flash !== null) {
            $response = $response->with('error', $flash);
        }

        throw new HttpResponseException($response);
    }

    /**
     * Cost snapshots for the lines of an edited order (keyed like $lines). The edit form
     * resubmits every line, so a line that is unchanged (same product, variant, qty, unit
     * price and line discount as a line already on the order) keeps that line's snapshot;
     * each old line can be matched once. Any other line is new or edited and takes the
     * current product / variant cost.
     */
    private function editedOrderUnitCosts($oldItems, array $lines): array
    {
        $costs = OrderItem::currentUnitCosts($lines);
        $unmatched = $oldItems->all();

        foreach ($lines as $i => $line) {
            foreach ($unmatched as $k => $old) {
                if ($this->isSameOrderLine($old, $line)) {
                    $costs[$i] = $old->unit_cost;
                    unset($unmatched[$k]);
                    break;
                }
            }
        }

        return $costs;
    }

    /** N1: mirrored by isSameOrderLine() in resources/js/lib/orderTotals.js (the form's totals preview) - change both. */
    private function isSameOrderLine(OrderItem $old, array $line): bool
    {
        // A zero discount means "no discount" whatever its type; a missing type counts as flat
        $discount = fn ($type, $value) => (float) $value > 0 ? [$type ?: 'flat', round((float) $value, 2)] : [null, 0.0];

        return (int) $old->product_id === (int) $line['product_id']
            && (int) $old->variant_id === (int) ($line['variant_id'] ?? 0)
            && (int) $old->qty === (int) $line['qty']
            && round((float) $old->unit_price, 2) === round((float) $line['unit_price'], 2)
            && $discount($old->line_discount_type, $old->line_discount_value)
                === $discount($line['line_discount_type'] ?? null, $line['line_discount_value'] ?? 0);
    }

    /**
     * M2: the GST rate each edited line was saved with, keyed like $lines, for the lines already on the order. Each old
     * line is matched once: first to an identical line (same product, variant, quantity, price and discount - so
     * reordered, unchanged lines keep their own rates), then to a line of the same product and variant whose quantity,
     * price or discount changed. A line left unmatched (added, or its product / variant replaced) gets no entry and
     * takes the product's current rate.
     * N1: mirrored by savedLineTaxRates() in resources/js/lib/orderTotals.js (the form's totals preview) - change both.
     */
    private function savedLineTaxRates($oldItems, array $lines): array
    {
        $rates = [];
        $unmatched = $oldItems->all();
        $passes = [
            fn (OrderItem $old, array $line) => $this->isSameOrderLine($old, $line),
            fn (OrderItem $old, array $line) => (int) $old->product_id === (int) $line['product_id']
                && (int) $old->variant_id === (int) ($line['variant_id'] ?? 0),
        ];
        foreach ($passes as $matches) {
            foreach ($lines as $i => $line) {
                if (array_key_exists($i, $rates)) {
                    continue;
                }
                foreach ($unmatched as $k => $old) {
                    if ($matches($old, $line)) {
                        $rates[$i] = (float) $old->tax_rate;
                        unset($unmatched[$k]);
                        break;
                    }
                }
            }
        }

        return $rates;
    }

    /**
     * Stamp each line with its product's tax_rate and a computed tax_amount.
     * In inclusive mode the line_total already contains tax (extracted out);
     * in exclusive mode tax is added on top.
     * M2: $savedRates (keyed like $items) - an edited order's lines keep the rate they were saved with.
     * H2: $orderDiscount - the order discount / coupon amount the total subtracts. GST is charged on what remains of each
     * line after it: the discount is shared across the lines in proportion to their line totals, and each line's GST is
     * its own rate on its remainder. Without an order discount every line is taxed exactly as before.
     * N1: this arithmetic and rounding (and the totals in store() / update()) are mirrored by orderTotals() in
     * resources/js/lib/orderTotals.js, the form's totals preview - change both.
     */
    private function applyLineTaxes(array $items, bool $pricesIncludeTax, array $savedRates = [], float $orderDiscount = 0): array
    {
        $productIds = collect($items)->pluck('product_id')->unique()->all();
        // withTrashed: editing an order that contains an archived product must keep that line's GST rate.
        $rates = Product::withTrashed()->whereIn('id', $productIds)->pluck('tax_rate', 'id')->all();

        $base = 0; // H2: the line totals the order discount is shared across
        foreach ($items as $item) {
            $base += (float) $item['line_total'];
        }

        $taxTotal = 0;
        $stamped = [];
        foreach ($items as $i => $item) {
            $rate = array_key_exists($i, $savedRates) ? (float) $savedRates[$i] : (float) ($rates[$item['product_id']] ?? 0);
            $lineTotal = (float) $item['line_total'];
            // H2: this line's share of the order discount comes off before its GST is worked out
            $taxable = $orderDiscount > 0 && $base > 0 ? max(0, $lineTotal - $orderDiscount * $lineTotal / $base) : $lineTotal;
            if ($rate <= 0) {
                $taxAmount = 0;
            } elseif ($pricesIncludeTax) {
                $taxAmount = $taxable * $rate / (100 + $rate);
            } else {
                $taxAmount = $taxable * $rate / 100;
            }
            $taxTotal += $taxAmount;
            $stamped[] = array_merge($item, [
                'tax_rate' => $rate,
                'tax_amount' => DiscountLimits::money($taxAmount), // H1: rounded as before, never -0.0
            ]);
        }

        return [$stamped, DiscountLimits::money($taxTotal)];
    }
}
