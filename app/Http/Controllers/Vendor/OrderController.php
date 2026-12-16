<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderOffer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\CouponService;
use App\Services\OrderOfferPricing;
use App\Services\OrderOfferWriter;
use App\Services\StockService;
use App\Services\WhatsApp\AutoSend;
use App\Support\BusinessTime;
use App\Support\DiscountLimits;
use App\Support\OrderAmountLimits;
use App\Support\OrderLineMatch;
use App\Support\OrderStatusTransitions;
use App\Support\ProductImages;
use App\Support\StoreLock;
use App\Support\WhatsappNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use LogicException;

class OrderController extends Controller
{
    /**
     * Orders audit C1: an order may only use a customer of its own store. The same message for another store's
     * customer and for an id that doesn't exist, so nothing about another store is revealed.
     */
    private const CUSTOMER_UNAVAILABLE = 'The selected customer is not available in this store.';

    /** Duplicate refused: the order's customer is not one of this store's active customers (C1 / C2, follow-up #1). */
    private const DUPLICATE_CUSTOMER_UNAVAILABLE = "This order can't be duplicated: its customer is not available in this store.";

    /**
     * Customers audit follow-up #3B (approved 2026-12-08): an order is OPEN while Draft or Confirmed. No order may be saved
     * open while its customer is deleted (option B forbids deleting a customer who has one; this closes the other ways in).
     */
    private const OPEN_STATUSES = ['draft', 'confirmed'];

    /** Orders audit M3: a save from a page opened before someone else changed the order (see orderVersion()). */
    private const STALE_ORDER_PAGE = 'This order was changed by someone else after you opened this page (for example its status or payment). '
        . 'Nothing was saved. Reload the page to see the latest version, then try again.';

    /** Offers Phase 3 (Q9): the offers the save works out differ from the ones the form showed (its fingerprint). */
    private const OFFERS_CHANGED = 'The offers on this order changed after its totals were shown (an offer started, ended, was changed, switched off or removed). '
        . 'Nothing was saved. Check the updated offers and totals, then save again.';

    /**
     * Stock history (ledger): every order operation that moves stock takes a snapshot of its locked stock rows
     * before moveStock() and records the NET change per row (StockService::recordChanges) as the LAST step of its
     * transaction - after customer stats, coupons and (for a delete) the order row itself - so the ledger insert
     * never lengthens the time between the order's existing locks (MySQL test L5-c). The stock rules, the
     * arithmetic in moveStock() and the lock order are unchanged.
     * Offers Phase 3: $offerPricing works out an order's offers (plain reads, no lock, no write) and $offerWriter writes its
     * order_offers rows (by primary key, before the ledger) - both inside the order's own transaction, which they never nest.
     */
    public function __construct(private StockService $stock, private OrderOfferPricing $offerPricing, private OrderOfferWriter $offerWriter)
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
            'offersActive' => $this->storeMayHaveRunningOffers($store), // Offers Phase 3: the form checks offers only then (the save always does)
            'today' => BusinessTime::today(), // Orders M11: the new order's default date is the shop's day (IST), not the UTC one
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
            'items' => 'required|array|min:1|max:1000', // Offers Phase 3 (Q22a): at most 1,000 lines (server only)
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.variant_id' => 'nullable|exists:product_variants,id',
            // L3: business limits - every status, cancelled included (validation runs before the stock check); at most 2 decimals
            'items.*.qty' => 'bail|required|integer|min:1|max:' . OrderAmountLimits::QTY_MAX,
            'items.*.unit_price' => ['bail', 'required', 'numeric', OrderAmountLimits::finite(OrderAmountLimits::UNIT_PRICE_TOO_LARGE), 'min:0',
                'max:' . OrderAmountLimits::UNIT_PRICE_MAX, 'decimal:0,2'],
            'items.*.line_discount_type' => 'nullable|in:flat,percent',
            'items.*.line_discount_value' => 'nullable|numeric|min:0',
            'items.*.reward' => 'sometimes|boolean', // Offers Phase 3: the line was added as an offer's reward
            'discount_type' => 'nullable|in:flat,percent',
            'discount_value' => 'nullable|numeric|min:0',
            'shipping_cost' => ['bail', 'nullable', 'numeric', OrderAmountLimits::finite(OrderAmountLimits::SHIPPING_TOO_LARGE), 'min:0',
                'max:' . OrderAmountLimits::SHIPPING_MAX, 'decimal:0,2'], // L3
            'payment_method' => 'required|in:cash,upi,bank_transfer,card',
            'payment_status' => 'required|in:paid,pending,partial',
            'notes' => 'nullable|string|max:' . OrderAmountLimits::NOTES_MAX, // L3: characters (Hindi included)
            'coupon_code' => 'nullable|string',
            'status' => 'nullable|in:draft,confirmed,delivered,cancelled',
            // Offers Phase 3: the offers the staff removed (Q16), and the fingerprint of the offers the form showed (Q9)
            'removed_offer_ids' => 'nullable|array|max:' . OrderOfferPricing::REMOVED_MAX,
            'removed_offer_ids.*' => 'integer|distinct',
            'offers_fingerprint' => 'nullable|string|max:64',
        ], [
            'sales_user_id.required' => 'Please select a salesperson for this order.',
            'sales_user_id.in' => 'The selected salesperson is not valid for this store.',
        ] + $this->customerMessages() + $this->quickAddMessages() + OrderAmountLimits::messages());

        // H1: a discount over its limit is refused - pure arithmetic, before any query, lock or write
        $this->refuseDiscountsOverTheLimit($validated);
        // Offers Phase 3 (R4): a reward line can't also have a line discount - the same kind of refusal, before anything else
        $this->refuseRewardLinesWithLineDiscounts($validated['items']);

        // H4: a quick-add customer's WhatsApp number must be valid and not already one of this store's customers
        // (checked before any transaction or lock; a duplicate saved meanwhile is caught at the insert below)
        $quickAddWhatsapp = $this->quickAddWhatsapp($store, $validated);

        // Products / variants must belong to this store; new lines need an Active product
        // (a quick check before any lock is taken; repeated on the locked rows below)
        if ($productErrors = $this->validateOrderProducts($store, $validated['items'])) {
            return back()->withErrors($productErrors)->withInput()->with('error', reset($productErrors));
        }

        // Issue #5: the rest is ONE transaction. The store's order-number lock is taken first (order numbers are
        // generated one at a time), then the products and variants of the lines (ascending id). Stock is checked and
        // moved on those locked rows, and a refusal (stock, coupon) rolls back everything already written.
        // Store Lock A2: the order-number lock is the store's lock row (store_locks); the store row only if that row is missing
        [$order, $stockSkipped] = DB::transaction(function () use ($store, $validated, $coupons, $quickAddWhatsapp) {
            StoreLock::tryHold($store, StoreLock::ORDER_NUMBERS) || $this->lockStoreRow($store);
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

            // Offers Phase 3: the order's offers, judged now (the save time, Q11) on the lines as submitted - plain reads (no lock),
            // after the stock-row locks and the reservations read. Refused, with nothing kept, when they are not the offers the
            // form showed (Q9) or a reward line isn't earned (Q6).
            $status = $validated['status'] ?? 'delivered';
            $priced = $this->offerPricing->price($store, $validated['items'], $validated['coupon_code'] ?? null,
                $validated['discount_value'] ?? null, $validated['removed_offer_ids'] ?? [], now());
            $this->refuseOfferProblems($priced, $validated['offers_fingerprint'] ?? null);

            $subtotal = 0;
            $processedItems = [];
            foreach ($validated['items'] as $key => $item) {
                $lineSubtotal = $item['qty'] * $item['unit_price'];
                // Q22c: a line discount without a type is flat (the same arithmetic as before for every typed one)
                $lineDiscountAmount = OrderOfferPricing::manualLineDiscount($item);
                // Offers Phase 3 (C4): an item offer / special price comes off the line itself (- 0.0 on a line without one)
                $offer = $this->lineOfferColumns($priced['result'], $key);

                $lineTotal = $lineSubtotal - $lineDiscountAmount - $offer['offer_discount_amount'];
                $subtotal += $lineTotal;

                $processedItems[] = [
                    ...$item,
                    'line_discount_amount' => round($lineDiscountAmount, 2),
                    'line_total' => DiscountLimits::money($lineTotal), // H1: rounded as before, never -0.0
                    ...$offer,
                ];
            }

            $orderDiscountAmount = 0;
            $offerOrderDiscount = 0.0; // Offers Phase 3: the order-discount offer's amount (D3: only when there is no coupon / manual discount)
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
                $this->refuseOrderDiscountOverSubtotal($discountType, $discountValue, $subtotal); // Offers Phase 3: H1 after the offers
                $orderDiscountAmount = $discountType === 'percent'
                    ? $subtotal * ($discountValue / 100)
                    : $discountValue;
            } elseif ($priced['result']['order_offer']) {
                $offerOrderDiscount = DiscountLimits::money((float) $priced['result']['order_offer']['discount']);
            }
            $this->guardOneOrderDiscount($orderDiscountAmount, $priced['result']);

            $pricesIncludeTax = $store->getSetting('prices_include_tax') === '1';
            // H2: GST on the amount after the order discount / coupon (Offers Phase 3, Q2: or the order-discount offer)
            [$processedItems, $taxTotal] = $this->applyLineTaxes($processedItems, $pricesIncludeTax, [], (float) $orderDiscountAmount + $offerOrderDiscount);

            $shippingCost = round((float) ($validated['shipping_cost'] ?? 0), 2);
            $total = ($pricesIncludeTax
                ? $subtotal - $orderDiscountAmount - $offerOrderDiscount
                : $subtotal + $taxTotal - $orderDiscountAmount - $offerOrderDiscount) + $shippingCost;

            // L3: every amount this order writes must fit its column - checked on exactly the values written below (no query);
            // Offers Phase 3: the offer amounts too - the lines', the order's and its order_offers rows' (built here for that)
            $savedSubtotal = DiscountLimits::money($subtotal); // H1: never -0.0
            $savedDiscount = DiscountLimits::money($orderDiscountAmount); // H1: never -0.0
            $savedTotal = round(max(0, $total), 2);
            $offerRows = $this->offerWriter->rows($priced['result'], $priced['models'], $priced['saved']);
            $this->refuseAmountsOverCapacity($processedItems, ['subtotal' => $savedSubtotal, 'discount_value' => $discountValue,
                'discount_amount' => $savedDiscount, 'tax_total' => $taxTotal, 'shipping_cost' => $shippingCost, 'total' => $savedTotal,
                'offer_discount_amount' => $offerOrderDiscount], $offerRows);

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
                // Offers Phase 3: the order-discount offer's amount, the offers the staff removed (C3), and U1's flag - offers
                // applied while the order is a draft or cancelled are checked again when it is confirmed or delivered
                'offer_discount_amount' => $offerOrderDiscount,
                'removed_offer_ids' => $priced['removed'] ?: null,
                'offers_check_pending' => false,
                'offers_provisional' => OrderOfferPricing::provisionalAfterSave($status, false, false, $offerRows !== []),
            ]);

            // M1: an order saved as cancelled holds no coupon - the coupon is checked and shown on it, but not used up
            if ($couponIssuance && ($validated['status'] ?? 'delivered') !== 'cancelled') {
                $coupons->redeem($couponIssuance, $order->id);
            }

            // Offers Phase 3: the offers applied (order_offers) - before the lines, which point at their rows
            $offerRowIds = $this->offerWriter->sync($order, collect(), $offerRows);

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
                ] + $this->offerLineValues($item, $offerRowIds));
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
                // Customers audit follow-up #3B (with #2): a new order's customer read again with a locking read, after the
                // stats (customer row locked last, as before) - deleted while this order was saved: refused, all rolled back
                $this->refuseDeletedCustomerAtSave($store, $customer->id, $order->status, true);
                if ($order->status === 'delivered') {
                    // WhatsApp W5: each new automatic coupon goes out when its switch is on (after the commit)
                    AutoSend::couponsIssued($store, $customer, $coupons->autoIssueFor($customer));
                }
            }
            // WhatsApp W5: the invoice / review request, when their switches are on - after the commit, never blocking the order
            AutoSend::orderCreated($store, $order);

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
            // Offers Phase 3 (Q15): the offers applied to it - names, kinds and savings (their terms, tier and special price
            // never go out: OrderOffer::$hidden)
            'orderOffers',
        ]);
        // ... and each line's offer label ("Kurta 20%", "Free belt: 1 free", "Buy 2 Get 1: 1 free"), null on a line without one
        $offerRows = $order->orderOffers->keyBy('id');
        foreach ($order->items as $item) {
            $row = $item->order_offer_id === null ? null : $offerRows->get($item->order_offer_id);
            $item->setAttribute('offer_label', $row?->lineLabel($item));
        }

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
            // WhatsApp W2: null unless the store has connected WhatsApp (the page then keeps its wa.me buttons)
            'whatsapp' => \App\Services\WhatsApp\WhatsappSender::orderPanel($store, $order),
            // Review suggestion (2026-12-16): the review text suggested to this order's customer (null before "Suggest a review")
            'reviewDraft' => \App\Models\ReviewDraft::where('order_id', $order->id)->first()?->summary(),
        ]);
    }

    public function edit(Request $request, Store $store, Order $order)
    {
        // N1: the lines in id order - the order update() matches the saved lines in (lockOrder), so the form's totals
        // preview (resources/js/lib/orderTotals.js) matches them the same way
        // N8: no customer record - the form uses order.customer_id and the minimal picker list below
        // Offers Phase 3: and the offers applied to it (order.order_offers - their terms, tier and special price never go out)
        $order->load(['items' => fn ($q) => $q->orderBy('id'), 'items.product', 'items.variant', 'orderOffers']);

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
            // Offers Phase 3: whether the form checks offers (the store runs some, or the order has saved / removed ones), the
            // offers the staff removed from it (by name), and the fingerprint of its offers as saved - what the form sends back
            // when nothing that affects them changes (null for a duplicated draft: its first save checks them again, Q10)
            'offersActive' => $order->orderOffers->isNotEmpty() || !empty($order->removed_offer_ids) || $this->storeMayHaveRunningOffers($store),
            'removedOffers' => $this->removedOffersForForm($store, $order),
            'offersFingerprint' => $this->savedOffersFingerprint($store, $order),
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
            'items' => 'required|array|min:1|max:1000', // Offers Phase 3 (Q22a): at most 1,000 lines (server only)
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.variant_id' => 'nullable|exists:product_variants,id',
            // L3: business limits - every status, cancelled included (validation runs before the stock check); at most 2 decimals
            'items.*.qty' => 'bail|required|integer|min:1|max:' . OrderAmountLimits::QTY_MAX,
            'items.*.unit_price' => ['bail', 'required', 'numeric', OrderAmountLimits::finite(OrderAmountLimits::UNIT_PRICE_TOO_LARGE), 'min:0',
                'max:' . OrderAmountLimits::UNIT_PRICE_MAX, 'decimal:0,2'],
            'items.*.line_discount_type' => 'nullable|in:flat,percent',
            'items.*.line_discount_value' => 'nullable|numeric|min:0',
            'items.*.reward' => 'sometimes|boolean', // Offers Phase 3: the line was added as an offer's reward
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
            // Offers Phase 3: the offers the staff removed (Q16 / C3), the fingerprint of the offers the form showed (Q9), and
            // "Re-check offers" (Q4)
            'removed_offer_ids' => 'nullable|array|max:' . OrderOfferPricing::REMOVED_MAX,
            'removed_offer_ids.*' => 'integer|distinct',
            'offers_fingerprint' => 'nullable|string|max:64',
            'recheck_offers' => 'nullable|boolean',
        ], [
            'sales_user_id.required' => 'Please select a salesperson for this order.',
            'sales_user_id.in' => 'The selected salesperson is not valid for this store.',
        ] + $this->customerMessages() + $this->quickAddMessages() + OrderAmountLimits::messages());

        // H1: a discount over its limit is refused - pure arithmetic, before any query, lock or write
        $this->refuseDiscountsOverTheLimit($validated);
        // Offers Phase 3 (R4): a reward line can't also have a line discount - the same kind of refusal, before anything else
        $this->refuseRewardLinesWithLineDiscounts($validated['items']);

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

            // Customers audit follow-up #3B: the order's own customer may be deleted (C2) - then it can't be saved Draft or
            // Confirmed. Refused here, before anything is written; checked again under lock at the end.
            $this->refuseOpenOrderOfDeletedCustomer($customer, $validated['status']);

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

            // Offers Phase 3: the order's offers for this save - plain reads (no lock), after the stock-row locks and the
            // reservations read, before anything is written. An edit that changes nothing they depend on keeps them exactly as
            // saved (KEPT); any other edit, "Re-check offers", a duplicated draft's first save or a provisional order being
            // confirmed / delivered judges them again now, the saved ones on their saved terms first (Q4 / U1 / U2). Refused,
            // with nothing written, when they are not the offers the form showed (Q9) or a reward line isn't earned (Q6).
            $priced = $this->offerPricing->price($store, $validated['items'], $validated['coupon_code'] ?? null, $validated['discount_value'] ?? null,
                $validated['removed_offer_ids'] ?? [], now(), $order, (bool) ($validated['recheck_offers'] ?? false), $validated['status']);
            $this->refuseOfferProblems($priced, $validated['offers_fingerprint'] ?? null);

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
            foreach ($validated['items'] as $key => $item) {
                $lineSubtotal = $item['qty'] * $item['unit_price'];
                $lineDiscountAmount = OrderOfferPricing::manualLineDiscount($item); // (no type counts as flat, as before)
                // Offers Phase 3 (C4): an item offer / special price comes off the line itself (- 0.0 on a line without one); on
                // the KEPT path these are the line's saved offer columns
                $offer = $this->lineOfferColumns($priced['result'], $key);
                $lineTotal = $lineSubtotal - $lineDiscountAmount - $offer['offer_discount_amount'];
                $subtotal += $lineTotal;
                $processedItems[] = [
                    ...$item,
                    'line_discount_amount' => round($lineDiscountAmount, 2),
                    'line_total' => DiscountLimits::money($lineTotal), // H1: rounded as before, never -0.0
                    ...$offer,
                ];
            }

            // 4. Apply coupon (or fall back to manual order discount; Offers Phase 3: else the order-discount offer, D3)
            $orderDiscountAmount = 0;
            $offerOrderDiscount = 0.0;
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
                $this->refuseOrderDiscountOverSubtotal($discountType, $discountValue, $subtotal); // Offers Phase 3: H1 after the offers
                $orderDiscountAmount = $discountType === 'percent'
                    ? $subtotal * ($discountValue / 100)
                    : $discountValue;
            } elseif ($priced['result']['order_offer']) {
                $offerOrderDiscount = DiscountLimits::money((float) $priced['result']['order_offer']['discount']);
            }
            $this->guardOneOrderDiscount($orderDiscountAmount, $priced['result']);

            // M2: an edit keeps the order's historical GST - the "prices include tax" mode it was saved with (not the
            // store's current setting) and, for each line already on the order, the GST rate that line was saved with.
            // A line added in this edit, or whose product / variant was replaced, takes the product's current rate.
            $pricesIncludeTax = (bool) $order->prices_include_tax;
            // H2: GST on the amount after the order discount / coupon (Offers Phase 3, Q2: or the order-discount offer)
            [$processedItems, $taxTotal] = $this->applyLineTaxes($processedItems, $pricesIncludeTax,
                $this->savedLineTaxRates($order->items, $processedItems), (float) $orderDiscountAmount + $offerOrderDiscount);

            $shippingCost = round((float) ($validated['shipping_cost'] ?? 0), 2);
            $total = ($pricesIncludeTax
                ? $subtotal - $orderDiscountAmount - $offerOrderDiscount
                : $subtotal + $taxTotal - $orderDiscountAmount - $offerOrderDiscount) + $shippingCost;

            // L3: every amount this order writes must fit its column - checked on exactly the values written below (no
            // query); a refusal rolls back the stock put back and the coupon released above, like a coupon refusal.
            // Offers Phase 3: the offer amounts too - the lines', the order's and its order_offers rows' (built here for that)
            $savedSubtotal = DiscountLimits::money($subtotal); // H1: never -0.0
            $savedDiscount = DiscountLimits::money($orderDiscountAmount); // H1: never -0.0
            $savedTotal = round(max(0, $total), 2);
            $offerRows = $this->offerWriter->rows($priced['result'], $priced['models'], $priced['saved']);
            $this->refuseAmountsOverCapacity($processedItems, ['subtotal' => $savedSubtotal, 'discount_value' => $discountValue,
                'discount_amount' => $savedDiscount, 'tax_total' => $taxTotal, 'shipping_cost' => $shippingCost, 'total' => $savedTotal,
                'offer_discount_amount' => $offerOrderDiscount], $offerRows);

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
                // Offers Phase 3: the order-discount offer's amount, the removed offers it keeps (C3), the duplicated draft's
                // re-check done (Q10), and U1's flag (cleared when confirmed / delivered; kept as it was on the KEPT path)
                'offer_discount_amount' => $offerOrderDiscount,
                'removed_offer_ids' => $priced['removed'] ?: null,
                'offers_check_pending' => false,
                'offers_provisional' => OrderOfferPricing::provisionalAfterSave($validated['status'], $priced['kept'], (bool) $order->offers_provisional,
                    $offerRows !== []),
            ]);

            // 6. Replace items. Cost snapshots: a line identical to one already on the order keeps
            //    that line's snapshot (NULL on old orders stays NULL); new or edited lines take the
            //    current product / variant cost.
            $unitCosts = $this->editedOrderUnitCosts($order->items()->get(), $processedItems);
            $order->items()->delete();
            // Offers Phase 3: the offers applied (order_offers) against the saved rows, by primary key - nothing is written when
            // nothing differs (the KEPT path) - before the new lines, which point at their rows
            $offerRowIds = $this->offerWriter->sync($order, $priced['saved'], $offerRows);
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
                ] + $this->offerLineValues($item, $offerRowIds));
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
            // Customers audit follow-ups #2 / #3B: the order's customer read again, with a locking read, now - after the
            // stats (the customer row is locked last, as before). Deleted while this save ran: refused, all rolled back.
            $this->refuseDeletedCustomerAtSave($store, $customer->id, $validated['status'], (int) $previousCustomerId !== (int) $customer->id);
            if (!$wasDelivered && $validated['status'] === 'delivered' && !$customer->trashed()) {
                $fresh = $customer->fresh();
                AutoSend::couponsIssued($store, $fresh, $coupons->autoIssueFor($fresh)); // WhatsApp W5 (after the commit)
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

            // Customers audit follow-up #3B: no order of a deleted customer is saved Draft or Confirmed - reopening a
            // cancelled or delivered one, or keeping a legacy open one open. Refused here, before anything is written,
            // with a plain read placed AFTER the stock-row locks (M6: no plain read may run before them - on MySQL it would
            // start the snapshot the reservations are read from too early); checked again under lock at the end.
            if (in_array($validated['status'], self::OPEN_STATUSES, true)) {
                $this->refuseOpenOrderOfDeletedCustomer($store->customers()->withTrashed()->find($order->customer_id), $validated['status']);
            }

            if ($claiming && ($stockErrors = $this->checkStockAvailability($order->items->all(), $locked, [],
                    $this->reservedByOtherOrders($store, $locked, $order->id), [], $delivering))) {
                $this->refuse([], $this->claimRefusal($validated['status']) . $this->joinStockMessages($stockErrors));
            }
            // Delivering a confirmed order uses its own reservation: it needs the units on hand, like before (lines summed)
            if (!$claiming && $delivering && ($stockErrors = $this->checkStockAvailability($order->items->all(), $locked))) {
                $this->refuse([], "Can't mark this order as delivered — not enough stock: " . $this->joinStockMessages($stockErrors));
            }

            // Offers Phase 3 (U1 / C1): offers applied while the order was a draft or cancelled must still be running when it is
            // confirmed or delivered from here - else refused, nothing written (the form re-checks them). Plain reads of this
            // order's offers only for such an order (none otherwise); money is never worked out here. The flag is cleared in the
            // status UPDATE below - no statement of its own.
            $offerFields = $this->refuseNotRunningOffers($store, $order, $validated['status']);

            // M1: a cancelled order holds no coupon - cancelling releases the copy it redeemed (the order keeps the code and
            // discount as a record); making it active again takes a copy back, or is refused. An order cancelled before this
            // rule that still holds its copy keeps it.
            $cancelling = $oldStatus !== 'cancelled' && $validated['status'] === 'cancelled';
            $reactivating = $oldStatus === 'cancelled' && $validated['status'] !== 'cancelled';
            $heldCoupon = ($cancelling || $reactivating) ? $this->lockIssuanceUsedBy($order) : null;
            $takenBack = ($reactivating && !$heldCoupon) ? $this->lockCouponToTakeBack($store, $order, $order->customer_id) : null;

            $order->update($validated + $offerFields);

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
                // Customers audit follow-up #3B: read again with a locking read, after the stats (customer row locked last)
                $this->refuseDeletedCustomerAtSave($store, $customer->id, $validated['status'], false);
                if ($delivering && !$customer->trashed()) {
                    $fresh = $customer->fresh();
                    AutoSend::couponsIssued($store, $fresh, $coupons->autoIssueFor($fresh)); // WhatsApp W5 (after the commit)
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
        // Offers Phase 3 (Q10 / C7): an order that had offers (an order_offers row, or a line added as a reward) is copied
        // WITHOUT them - its normal lines only, at their prices before offers - and the copy's first save through the form judges
        // its offers again. Read here, before the transaction, so the store-row lock stays its first statement (Issue #5).
        $hadOffers = $order->items->contains(fn (OrderItem $item) => $item->is_reward)
            || OrderOffer::where('order_id', $order->id)->exists();
        $lines = $hadOffers ? $order->items->reject(fn (OrderItem $item) => $item->is_reward)->values() : $order->items;
        if ($lines->isEmpty() && $hadOffers) {
            return back()->with('error', "This order can't be duplicated: it only has reward items.");
        }

        // The copy is a new order, so it may only contain this store's Active products.
        $unavailable = $lines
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
            return back()->with('error', self::DUPLICATE_CUSTOMER_UNAVAILABLE);
        }

        // Issue #5: one transaction; the store's order-number lock is taken first, so order numbers are generated one at a time
        // (Store Lock A2: the store's lock row; the store row only if that row is missing)
        $copy = DB::transaction(function () use ($store, $order, $lines, $hadOffers) {
            StoreLock::tryHold($store, StoreLock::ORDER_NUMBERS) || $this->lockStoreRow($store);

            // Customers audit follow-up #1 (approved 2026-12-08): the check above ran before any lock, so the customer is
            // checked again here, under the store's order lock (a customer delete takes it first too), with a locking
            // read - it sees the latest committed row: a customer deleted meanwhile is refused, nothing written. The copy's
            // order insert locks the customer row anyway (orders.customer_id foreign key): locked a few statements
            // earlier, after the store lock as before - the flows that could wait on it take the store lock first or lock
            // the customer row themselves, so no new wait cycle.
            if ($this->lockCustomerRow($store, $order->customer_id)?->trashed() !== false) {
                $this->refuse([], self::DUPLICATE_CUSTOMER_UNAVAILABLE);
            }

            // M2 (approved follow-up): the copy is a NEW order, so it takes today's GST - each product's current rate
            // and the store's current "prices include tax" setting - while the original keeps its historical values.
            // Prices, quantities, discounts and shipping are copied as before; the total follows the new tax.
            $pricesIncludeTax = $store->getSetting('prices_include_tax') === '1';
            if ($hadOffers) {
                // Offers Phase 3: the copy's amounts without the offers (refused, nothing written, when one doesn't fit - L3)
                [$money, $taxedLines] = $this->duplicateMoneyWithoutOffers($order, $lines, $pricesIncludeTax);
            } else {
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
                // (the same values as before: the order's subtotal, discount and line totals as saved)
                $money = ['subtotal' => $order->subtotal, 'discount_amount' => $order->discount_amount, 'tax_total' => $taxTotal,
                    'total' => round(max(0, $total), 2)];
            }

            $copy = $store->orders()->create([
                'order_number' => Order::generateOrderNumber($store->id),
                'customer_id' => $order->customer_id,
                'order_date' => BusinessTime::today(), // Orders M11: the shop's day (IST)
                'subtotal' => $money['subtotal'],
                'discount_type' => $order->discount_type,
                'discount_value' => $order->discount_value,
                'discount_amount' => $money['discount_amount'],
                'tax_total' => $money['tax_total'],
                'prices_include_tax' => $pricesIncludeTax,
                'shipping_cost' => $order->shipping_cost,
                'total' => $money['total'],
                'payment_method' => $order->payment_method,
                'payment_status' => 'pending',
                'status' => 'draft',
                'notes' => $order->notes,
                'coupon_code' => null,
                // Offers Phase 3: every copy's first save through the form judges its offers again (Q10); it holds none yet (U1).
                // No order_offers row, order-offer amount or removed offers is copied (the columns keep their defaults).
                'offers_check_pending' => true,
                'offers_provisional' => false,
            ]);

            // The copy is a new order: snapshot today's costs, not the original order's
            $unitCosts = OrderItem::currentUnitCosts(
                $lines->map(fn ($item) => ['product_id' => $item->product_id, 'variant_id' => $item->variant_id])->all()
            );

            // (a line's offer columns keep their defaults: no offer, not a reward)
            foreach ($lines as $i => $item) {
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
                    'line_total' => $taxedLines[$i]['line_total'], // without offers: the line's line_total as saved
                    'tax_rate' => $taxedLines[$i]['tax_rate'],
                    'tax_amount' => $taxedLines[$i]['tax_amount'],
                ]);
            }

            return $copy;
        }, 3);

        if (!$hadOffers) {
            return redirect()->route('orders.edit', $copy)->with('success', 'Order duplicated as draft. Edit and save to confirm.');
        }

        return redirect()->route('orders.edit', $copy)->with('success', 'Order duplicated as draft without its offers. Offers are checked again when you save it.'
            . ($lines->count() < $order->items->count() ? ' Reward items were not copied.' : ''));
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
        // WhatsApp W2: the same document the public link and WhatsApp send
        $pdf = \App\Services\InvoicePdf::make($order);
        $filename = \App\Services\InvoicePdf::filename($order);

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
     * Customers audit follow-up #3B (approved 2026-12-08, strict): refuses saving an order Draft or Confirmed when its
     * customer is deleted - whatever the order's status was (reopening a Cancelled / Delivered order, or keeping a legacy
     * open order open). Such an order can still be delivered, cancelled or deleted. $customer: the order's customer as
     * this request read it (null: none of this store - a legacy order of another store's customer is not judged here).
     */
    private function refuseOpenOrderOfDeletedCustomer(?Customer $customer, string $status): void
    {
        if ($customer?->trashed() && in_array($status, self::OPEN_STATUSES, true)) {
            $message = "This order's customer ({$customer->name}) has been deleted, so the order can't be saved as " . ucfirst($status)
                . ": an order of a deleted customer can't stay open. It can still be delivered, cancelled or deleted.";
            $this->refuse(['status' => $message], $message);
        }
    }

    /**
     * Customers audit follow-ups #2 / #3B (approved 2026-12-08): the last check of an order save, against a customer
     * deleted WHILE it ran. The plain reads before it come from the transaction's snapshot (REPEATABLE READ), so the
     * order's customer is read again here with a LOCKING read, which sees the latest committed row. Called right after
     * the customer's stats: the customer row is locked last, exactly where the stats UPDATE locks it (or would, had the
     * totals changed) - after the order / store lock, stock rows and coupon issuances - so the lock order is unchanged.
     * Locking the customer earlier could deadlock with a customer delete (which locks that customer's orders, then the
     * customer). Refuses - and the whole save rolls back - when the customer is deleted and:
     *  - $newToOrder (a new order, or an edit that moved the order to this customer): never a deleted customer, whatever
     *    the status (C2) - the same field error as the validation;
     *  - otherwise, the order is saved Draft or Confirmed (#3B).
     */
    private function refuseDeletedCustomerAtSave(Store $store, int $customerId, string $status, bool $newToOrder): void
    {
        $customer = $this->lockCustomerRow($store, $customerId);
        if (!$customer?->trashed()) {
            return;
        }
        if ($newToOrder) {
            $this->refuse(['customer_id' => self::CUSTOMER_UNAVAILABLE]);
        }
        $this->refuseOpenOrderOfDeletedCustomer($customer, $status);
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
     * Offers Phase 3 (R4): refuses the request - field errors (items.N.line_discount_value), like H1's - when a line added as
     * an offer's reward also has a line discount. Pure arithmetic (OrderOfferPricing::rewardManualDiscountErrors()), called
     * right after refuseDiscountsOverTheLimit(), so a refused order touches nothing: no query, no lock, no write.
     */
    private function refuseRewardLinesWithLineDiscounts(array $items): void
    {
        if ($errors = OrderOfferPricing::rewardManualDiscountErrors($items)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * L3: refuses the order from inside its transaction - like a stock or coupon refusal, rolling back everything this
     * request already wrote - when an amount it is about to write doesn't fit its MySQL column (see
     * App\Support\OrderAmountLimits): the message under the line or in the list near Save, the first one also in the top
     * banner. Pure arithmetic on the values to be written: no query.
     * Offers Phase 3: $lines carry their offer columns, $order its offer_discount_amount, and $offers are the order_offers rows
     * about to be written (OrderOfferWriter::rows()) - all checked after the existing amounts.
     */
    private function refuseAmountsOverCapacity(array $lines, array $order, array $offers = []): void
    {
        if ($refusal = OrderAmountLimits::capacityRefusal($lines, $order, $offers)) {
            $this->refuse($refusal['errors'], $refusal['banner']);
        }
    }

    /**
     * Offers Phase 3, from inside the order transaction (a refusal keeps nothing): refuses the save when its offers are not
     * the ones the form showed - their fingerprint (OrderOfferPricing::fingerprint()) differs from the one sent (Q9). None sent
     * counts as "no offers", so a page that showed none (or a form from before offers) is refused only when an offer applies
     * now. The reason goes under the offers and in the top banner. Then refuses a reward line the order doesn't earn, or with
     * more units than the offer covers (Q6: the field errors under those lines, the first in the banner; never on the KEPT
     * path).
     */
    private function refuseOfferProblems(array $priced, ?string $sentFingerprint): void
    {
        if (!hash_equals($priced['fingerprint'], $sentFingerprint ?? OrderOfferPricing::NO_OFFERS)) {
            $this->refuse(['offers' => self::OFFERS_CHANGED], self::OFFERS_CHANGED);
        }
        if ($errors = $priced['errors']) {
            $this->refuse($errors, reset($errors));
        }
    }

    /**
     * Offers Phase 3 (U1 / C1), quickUpdate(): an order whose offers were applied while it was a draft or cancelled
     * (offers_provisional) is confirmed or delivered from the order page only while every one of them is still running -
     * this store's offer, switched on and inside its schedule now (OrderOfferPricing::notRunningOffers(): plain reads of the
     * order's offer rows and their offers, no lock). Otherwise refused with the first one's name, from inside the transaction:
     * nothing is written and the flag stays (the edit form re-checks the offers). $order: re-read under its lock. Returns
     * what the status UPDATE adds: ['offers_provisional' => false] when the flag is cleared, else [] - and no query at all for
     * any other status or an order without the flag. Money is never worked out here.
     */
    private function refuseNotRunningOffers(Store $store, Order $order, string $newStatus): array
    {
        if (!in_array($newStatus, ['confirmed', 'delivered'], true) || !$order->offers_provisional) {
            return [];
        }
        if ($names = $this->offerPricing->notRunningOffers($store, $order, now())) {
            $this->refuse([], "This order can't be " . ($newStatus === 'delivered' ? 'marked as delivered' : 'confirmed')
                . " from here: the offer \"{$names[0]}\" has ended, been switched off or been deleted since it was added. "
                . 'Open the order, re-check offers and save.');
        }

        return ['offers_provisional' => false];
    }

    /**
     * Offers Phase 3 (Q10 / C7), duplicate(): the amounts of a copy of an order that had offers, copied WITHOUT them. $lines:
     * its normal lines (reward lines are not copied), each at its amount before offers - its line_total plus the offer
     * discount it had (its manual line discount stays). The subtotal as store() works it out: qty x unit price less the manual
     * line discount, summed, then rounded. The order discount is taken again on it: a percentage of the new subtotal, a fixed
     * amount (or one saved without a type) at most the new subtotal - never CouponService::discountOnTerms() (its type can't
     * be null). No order-discount offer. GST as on any order (H2) at today's rates (M2). Refused from inside the transaction -
     * nothing written - when an amount doesn't fit its column (L3): an offer can have kept a line within its column that its
     * full price doesn't fit. Returns [subtotal / discount_amount / tax_total / total, the lines with line_total, tax_rate and
     * tax_amount (keyed like $lines)].
     */
    private function duplicateMoneyWithoutOffers(Order $order, Collection $lines, bool $pricesIncludeTax): array
    {
        $subtotal = 0;
        $copied = [];
        foreach ($lines as $item) {
            $line = ['product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'qty' => $item->qty, 'unit_price' => $item->unit_price,
                'line_discount_type' => $item->line_discount_type, 'line_discount_value' => $item->line_discount_value];
            $subtotal += $item->qty * $item->unit_price - OrderOfferPricing::manualLineDiscount($line);
            $copied[] = $line + [
                'line_discount_amount' => $item->line_discount_amount,
                'line_total' => DiscountLimits::money((float) $item->line_total + (float) $item->offer_discount_amount),
            ];
        }
        $subtotal = DiscountLimits::money($subtotal);
        $discount = $order->discount_type === 'percent'
            ? DiscountLimits::money($subtotal * (min((float) $order->discount_value, 100.0) / 100))
            : DiscountLimits::money(min((float) $order->discount_amount, $subtotal));

        [$copied, $taxTotal] = $this->applyLineTaxes($copied, $pricesIncludeTax, [], $discount);
        $shipping = (float) $order->shipping_cost;
        $total = ($pricesIncludeTax ? $subtotal - $discount : $subtotal + $taxTotal - $discount) + $shipping;
        $money = ['subtotal' => $subtotal, 'discount_amount' => $discount, 'tax_total' => $taxTotal, 'total' => round(max(0, $total), 2)];

        $this->refuseAmountsOverCapacity($copied, $money + ['discount_value' => $order->discount_value, 'shipping_cost' => $shipping]);

        return [$money, $copied];
    }

    /**
     * Offers Phase 3: what the offers did to the order's line $key (keyed as submitted) in price()'s result - the offer applied
     * to it (its offer id: the order_offers row is known once written), the amount it takes off the line, its units (a reward
     * line's units at the special price, a Buy X Get Y line's discounted units, else 0) and whether it is a reward line, as
     * judged. A line no offer touched gets the columns' defaults: null, 0.0, 0, false.
     */
    private function lineOfferColumns(array $result, int|string $key): array
    {
        $line = $result['lines'][$key] ?? null;
        $offerId = $line['offer_id'] ?? null;
        $units = 0;
        if ($line !== null && $line['reward']) {
            $units = (int) $line['reward_units'];
        } elseif ($offerId !== null) {
            foreach ($result['item_offers'] as $applied) {
                if ((int) $applied['offer_id'] === (int) $offerId) {
                    $units = (int) ($applied['units'][$key] ?? 0);
                    break;
                }
            }
        }

        return [
            'offer_id' => $offerId === null ? null : (int) $offerId,
            'offer_discount_amount' => DiscountLimits::money((float) ($line['discount'] ?? 0)),
            'offer_units' => $units,
            'is_reward' => (bool) ($line['reward'] ?? false),
        ];
    }

    /** Offers Phase 3: a processed line's offer columns as written - its order_offers row found by its offer ($rowIds: OrderOfferWriter::sync()). */
    private function offerLineValues(array $item, array $rowIds): array
    {
        $offerId = $item['offer_id'];

        return [
            'order_offer_id' => $offerId === null ? null
                : ($rowIds[$offerId] ?? throw new LogicException("Offer #{$offerId} is on an order line, but no order_offers row was written for it.")),
            'offer_discount_amount' => $item['offer_discount_amount'],
            'offer_units' => $item['offer_units'],
            'is_reward' => $item['is_reward'],
        ];
    }

    /**
     * Offers Phase 3: H1 once more, on the subtotal the order is saved with - after its line discounts AND its item offers /
     * special prices (refuseDiscountsOverTheLimit() checked the manual order discount before them): a flat amount over it is
     * refused with H1's field error, from inside the transaction (nothing kept). Without offers that is H1's own subtotal, so
     * nothing more is refused.
     */
    private function refuseOrderDiscountOverSubtotal(?string $type, $value, $subtotal): void
    {
        if ($message = DiscountLimits::orderDiscountOverSubtotal($type, $value, (float) $subtotal)) {
            $this->refuse(['discount_value' => $message]);
        }
    }

    /**
     * Offers Phase 3 (D3 / Q1): an order holds a coupon or manual order discount OR an order-discount offer, never both. The
     * engine was told the slot is taken by the same test the coupon / manual branches use (OrderOfferPricing::
     * orderDiscountTaken()), so this only guards that they agree: a LogicException (nothing kept), not a refusal.
     */
    private function guardOneOrderDiscount($orderDiscountAmount, array $result): void
    {
        if ((float) $orderDiscountAmount > 0 && (float) ($result['order_offer']['discount'] ?? 0) > 0) {
            throw new LogicException('An order discount (coupon or manual) and an order-discount offer were both applied to one order.');
        }
    }

    /**
     * Offers Phase 3: whether this store has an offer that may be running - switched on and not ended (one cheap exists
     * query). It only tells the order form whether to check offers at all; a save always judges them.
     */
    private function storeMayHaveRunningOffers(Store $store): bool
    {
        // Orders M11: ends_at holds the shop's wall-clock time (IST), so it is compared with the shop's clock
        return $store->offers()->where('active', true)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', BusinessTime::now()->format('Y-m-d H:i:s')))
            ->exists();
    }

    /**
     * Offers Phase 3 (C3): the offers the staff removed from this order, [{offer_id, name}] as saved - today's name (this
     * store's offer, whatever its status), else the name the order saved it with, else "Deleted offer".
     */
    private function removedOffersForForm(Store $store, Order $order): array
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($order->removed_offer_ids ?? []))));
        if ($ids === []) {
            return [];
        }
        $names = $store->offers()->whereIn('id', $ids)->pluck('name', 'id')->all();
        $saved = $order->orderOffers->pluck('name', 'offer_id')->all();

        return array_map(fn (int $id) => ['offer_id' => $id, 'name' => $names[$id] ?? $saved[$id] ?? OrderOfferPricing::DELETED_OFFER], $ids);
    }

    /**
     * Offers Phase 3 (Q9): the fingerprint of the order's offers as saved - price() on the KEPT path, for its lines exactly as
     * the form submits them again (reward lines marked), its slot and its removed offers: what the form sends back while
     * nothing the offers depend on changes. Null for a duplicated draft (offers_check_pending): its first save judges the
     * offers again, so the form asks the preview first. $order: its lines (id order) and offers already loaded - no re-read.
     */
    private function savedOffersFingerprint(Store $store, Order $order): ?string
    {
        if ($order->offers_check_pending && $order->status === 'draft') {
            return null;
        }
        $lines = $order->items->map(fn (OrderItem $item) => [
            'product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'qty' => $item->qty, 'unit_price' => $item->unit_price,
            'line_discount_type' => $item->line_discount_type, 'line_discount_value' => $item->line_discount_value,
        ] + ($item->is_reward ? ['reward' => true] : []))->values()->all();

        return $this->offerPricing->price($store, $lines, $order->coupon_code, $order->discount_value, $order->removed_offer_ids ?? [], now(),
            $order, false, $order->status)['fingerprint'];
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
        // Customers NEW-1: "+" and 10 digits read as an old Indian number - the check below would miss its +91 customer
        if (WhatsappNumber::lacksCountryCode($number)) {
            throw ValidationException::withMessages(['new_customer.whatsapp' => WhatsappNumber::NEEDS_COUNTRY_CODE]);
        }

        // CU-H1: also a customer saved with a wrong form of this number before the fix (the oldest match is named)
        $existing = $store->customers()->whereIn('whatsapp', Customer::whatsappLookupValues($number))->orderBy('id')->value('name');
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

    /**
     * Customers audit follow-ups #1 / #2 / #3B (approved 2026-12-08): this store's customer row (deleted or not), read
     * with a locking read - the latest committed row, not the transaction's snapshot - and locked for the rest of the
     * transaction. Taken LAST in an order save (after the store / order lock, stock rows and coupon issuances: where the
     * customer stats UPDATE locks it anyway), and right after the store lock in a duplicate. Null: not this store's.
     */
    private function lockCustomerRow(Store $store, ?int $customerId): ?Customer
    {
        return $customerId
            ? $store->customers()->withTrashed()->whereKey($customerId)->lockForUpdate()->first(['id', 'name', 'deleted_at'])
            : null;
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
     * Offers Phase 3: the offer fields (offer_discount_amount, removed_offer_ids, offers_check_pending, offers_provisional) and
     * the order_offers rows are not part of it (its fields are unchanged): a form save changes them only together with the
     * lines, which it re-creates (new line ids), and offers_provisional is only ever cleared together with a status change.
     * The edit page's offers fingerprint (offersFingerprint) covers the offers themselves.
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

    /**
     * N1: mirrored by isSameOrderLine() in resources/js/lib/orderTotals.js (the form's totals preview) - change both.
     * Offers Phase 3: the rule itself is App\Support\OrderLineMatch::same() (unchanged), shared with the offers' KEPT path.
     */
    private function isSameOrderLine(OrderItem $old, array $line): bool
    {
        return OrderLineMatch::same($old, $line);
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
     * Offers Phase 3 (Q2): $orderDiscount is the coupon / manual order discount PLUS the order-discount offer's amount (at most
     * one of them is above 0, D3), shared over ALL lines, reward lines included; item offers and special prices are already
     * inside each line's line_total (C4). Without offers this is exactly the amount above.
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
