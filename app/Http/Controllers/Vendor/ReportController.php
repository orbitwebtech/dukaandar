<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Store;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    /**
     * SQL expression for an order item's revenue net of the order-level
     * discount. `line_total` already reflects any line-level discount but
     * NOT the whole-order discount (which is only applied to orders.total),
     * so aggregating raw line_total overstates revenue. We allocate the
     * order discount proportionally to each line's share of the subtotal.
     * Because subtotal = Σ line_total per order, the adjusted lines sum
     * back to (subtotal − discount) exactly. Requires the query to join
     * `orders`. Returns a bare expression; wrap in SUM()/add an alias as
     * the caller needs.
     * Offers Phase 3: the order-discount offer (orders.offer_discount_amount,
     * kept apart from the coupon / manual discount_amount) is allocated the
     * same way - 0 on an order without one, so its figures don't change.
     * Item offers and special prices are already inside line_total. Reward
     * giveaways show a negative margin on the reward product's line; the
     * order's margin as a whole is correct.
     */
    private function netLineRevenueSql(): string
    {
        return 'order_items.line_total * (CASE WHEN orders.subtotal > 0 '
            . 'THEN (orders.subtotal - COALESCE(orders.discount_amount, 0) - COALESCE(orders.offer_discount_amount, 0)) / orders.subtotal '
            . 'ELSE 1 END)';
    }

    /**
     * SQL expression for an order item's unit cost: the cost snapshot saved on
     * the line when it was ordered, falling back to the CURRENT variant / product
     * cost for older lines saved before snapshots existed (unit_cost NULL).
     * NULL when no cost is known at all. Requires the query to (left) join
     * `products` and `product_variants`.
     */
    private function unitCostSql(): string
    {
        return 'COALESCE(order_items.unit_cost, product_variants.cost_price, products.cost_price)';
    }

    public function inventory(Request $request, Store $store)
    {
        $storeId = $store->id;

        $products = Product::where('store_id', $storeId)
            ->where('status', 'active')
            ->with('variants', 'category')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'type' => $p->type,
                'category' => $p->category?->name,
                'stock_qty' => $p->getTotalStock(),
                'low_stock_threshold' => $p->low_stock_threshold,
                'stock_status' => $p->getStockStatus(),
                'last_restocked_at' => $p->last_restocked_at?->format('Y-m-d'),
                'variants' => $p->type === 'variable' ? $p->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'attributes' => $v->attributes,
                    'sku' => $v->sku,
                    'stock_qty' => $v->stock_qty,
                    'low_stock_threshold' => $v->low_stock_threshold,
                ]) : null,
            ]);

        $slowDays = (int)$store->getSetting('slow_moving_days', '30');
        $slowMoving = Product::where('store_id', $storeId)
            ->where('status', 'active')
            ->with('category')
            ->get()
            ->map(function ($p) use ($storeId) {
                $lastOrdered = OrderItem::where('store_id', $storeId)
                    ->where('product_id', $p->id)
                    ->whereHas('order', fn ($q) => $q->whereIn('status', ['confirmed', 'delivered']))
                    ->latest('created_at')
                    ->first();

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'category' => $p->category?->name,
                    'stock_qty' => $p->getTotalStock(),
                    // Orders M11: the shop's day (IST) of the stored UTC time
                    'last_ordered' => $lastOrdered ? $lastOrdered->created_at->copy()->setTimezone(BusinessTime::zone())->format('Y-m-d') : null,
                    'days_since' => $lastOrdered ? now()->diffInDays($lastOrdered->created_at) : null,
                ];
            })
            ->filter(fn ($p) => $p['days_since'] === null || $p['days_since'] > $slowDays)
            ->values();

        return Inertia::render('Vendor/Reports/Inventory', [
            'products' => $products,
            'slowMoving' => $slowMoving,
            'slowDays' => $slowDays,
        ]);
    }

    public function sales(Request $request, Store $store)
    {
        $storeId = $store->id;

        $period = $request->input('period', 'this_month');
        [$startDate, $endDate] = $this->getDateRange($period, $request);

        $orders = Order::where('store_id', $storeId)
            ->whereIn('status', ['confirmed', 'delivered'])
            ->whereBetween('order_date', [$startDate, $endDate]);

        $totalRevenue = (clone $orders)->sum('total');
        $totalOrders = (clone $orders)->count();
        $avgOrderValue = $totalOrders > 0 ? $totalRevenue / $totalOrders : 0;

        // C2: deleted customers still count for the period they belong to, so past figures never change
        $newCustomers = Customer::withTrashed()->where('store_id', $storeId)
            // Orders M11: created_at holds UTC - the shop's days as the UTC instants they start and end at
            ->whereBetween('created_at', [$startDate->copy()->utc(), $endDate->copy()->utc()])
            ->count();

        $repeatCustomers = Customer::withTrashed()->where('store_id', $storeId)
            ->whereHas('orders', function ($q) use ($startDate, $endDate) {
                $q->whereIn('status', ['confirmed', 'delivered'])
                  ->whereBetween('order_date', [$startDate, $endDate]);
            }, '>=', 2)
            ->count();

        $revenueByDay = (clone $orders)
            ->select(DB::raw('DATE(order_date) as date'), DB::raw('SUM(total) as revenue'), DB::raw('COUNT(*) as count'))
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $topProducts = OrderItem::where('order_items.store_id', $storeId)
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at') // M4: deleted orders are left out (a join skips the model's soft-delete scope)
            ->whereIn('orders.status', ['confirmed', 'delivered'])
            ->whereBetween('orders.order_date', [$startDate, $endDate])
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->select('products.id', 'products.name', 'products.sku', DB::raw('SUM(' . $this->netLineRevenueSql() . ') as revenue'), DB::raw('SUM(order_items.qty) as qty'))
            ->groupBy('products.id', 'products.name', 'products.sku') // grouped by product id; name / SKU are labels
            ->orderByDesc('revenue')
            ->limit(10)
            ->get();

        $topCustomers = Order::where('orders.store_id', $storeId)
            ->whereIn('status', ['confirmed', 'delivered'])
            ->whereBetween('order_date', [$startDate, $endDate])
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->select('customers.name', 'customers.whatsapp', DB::raw('SUM(orders.total) as total_spent'), DB::raw('COUNT(*) as order_count'))
            ->groupBy('customers.id', 'customers.name', 'customers.whatsapp')
            ->orderByDesc('total_spent')
            ->limit(10)
            ->get();

        $paymentBreakdown = (clone $orders)
            ->select('payment_method', DB::raw('COUNT(*) as count'), DB::raw('SUM(total) as total'))
            ->groupBy('payment_method')
            ->get();

        $pendingPayments = Order::where('store_id', $storeId)
            ->where('payment_status', 'pending')
            ->whereIn('status', ['confirmed', 'delivered'])
            ->with('customer:id,name,whatsapp')
            ->orderBy('order_date')
            ->get(['id', 'order_number', 'customer_id', 'total', 'order_date']);

        // Sales by category — sum line totals grouped by product category
        $salesByCategory = OrderItem::where('order_items.store_id', $storeId)
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at') // M4: deleted orders are left out (a join skips the model's soft-delete scope)
            ->whereIn('orders.status', ['confirmed', 'delivered'])
            ->whereBetween('orders.order_date', [$startDate, $endDate])
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->select(
                DB::raw('COALESCE(categories.name, "Uncategorised") as name'),
                DB::raw('SUM(' . $this->netLineRevenueSql() . ') as revenue'),
                DB::raw('SUM(order_items.qty) as qty')
            )
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('revenue')
            ->get();

        // Sales by status — every order regardless of status filter
        $salesByStatus = Order::where('store_id', $storeId)
            ->whereBetween('order_date', [$startDate, $endDate])
            ->select('status', DB::raw('COUNT(*) as count'), DB::raw('SUM(total) as total'))
            ->groupBy('status')
            ->get();

        // Customer type mix — revenue contribution by VIP / regular / new
        $customerTypeMix = Order::where('orders.store_id', $storeId)
            ->whereIn('status', ['confirmed', 'delivered'])
            ->whereBetween('order_date', [$startDate, $endDate])
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->select('customers.type', DB::raw('SUM(orders.total) as total'), DB::raw('COUNT(*) as count'))
            ->groupBy('customers.type')
            ->get();

        // Hour of day — when do orders happen.
        // Orders M11: the hour of the shop's day (IST) at which each order was entered (created_at, stored in UTC). Grouped
        // here, not in SQL: IST is UTC+05:30, so one UTC hour is split over two hours of the shop's day.
        $byHour = [];
        foreach ((clone $orders)->toBase()->get(['created_at', 'total']) as $row) {
            $hour = BusinessTime::hourOf((string) $row->created_at);
            $byHour[$hour] ??= ['hour' => $hour, 'count' => 0, 'total' => 0.0];
            $byHour[$hour]['count']++;
            $byHour[$hour]['total'] += (float) $row->total;
        }
        ksort($byHour);
        $hourOfDay = array_values(array_map(fn (array $h) => array_merge($h, ['total' => round($h['total'], 2)]), $byHour));

        return Inertia::render('Vendor/Reports/Sales', [
            'stats' => [
                'totalRevenue' => round($totalRevenue, 2),
                'totalOrders' => $totalOrders,
                'avgOrderValue' => round($avgOrderValue, 2),
                'newCustomers' => $newCustomers,
                'repeatCustomers' => $repeatCustomers,
            ],
            'revenueByDay' => $revenueByDay,
            'topProducts' => $topProducts,
            'topCustomers' => $topCustomers,
            'paymentBreakdown' => $paymentBreakdown,
            'pendingPayments' => $pendingPayments,
            'salesByCategory' => $salesByCategory,
            'salesByStatus' => $salesByStatus,
            'customerTypeMix' => $customerTypeMix,
            'hourOfDay' => $hourOfDay,
            'period' => $period,
            'dateRange' => ['from' => $startDate->format('Y-m-d'), 'to' => $endDate->format('Y-m-d')],
        ]);
    }

    public function salesPersons(Request $request, Store $store)
    {
        $storeId = $store->id;

        $period = $request->input('period', 'this_month');
        [$startDate, $endDate] = $this->getDateRange($period, $request);

        $rows = $this->salesPersonRows($storeId, $store, $startDate, $endDate);

        $totalOrders = $rows->sum('order_count');
        $totalRevenue = $rows->sum('total_amount');
        $withSales = $rows->where('order_count', '>', 0);

        return Inertia::render('Vendor/Reports/SalesPersons', [
            'rows' => $rows->values(),
            'stats' => [
                'totalOrders' => $totalOrders,
                'totalRevenue' => round($totalRevenue, 2),
                'activeSalespeople' => $withSales->count(),
                'topPerformer' => $withSales->first()['name'] ?? null,
            ],
            'period' => $period,
            'dateRange' => ['from' => $startDate->format('Y-m-d'), 'to' => $endDate->format('Y-m-d')],
        ]);
    }

    /**
     * Per-salesperson order count and revenue within a date range. Includes the
     * owner and every current "sales" member (zero rows for those with no sales),
     * plus anyone who has orders in the range even if their role has since changed.
     */
    private function salesPersonRows(int $storeId, Store $store, $startDate, $endDate)
    {
        $grouped = Order::where('store_id', $storeId)
            ->whereIn('status', ['confirmed', 'delivered'])
            ->whereBetween('order_date', [$startDate, $endDate])
            ->leftJoin('users', 'users.id', '=', 'orders.sales_user_id')
            ->select(
                'orders.sales_user_id',
                DB::raw('COALESCE(users.name, "Unassigned") as name'),
                DB::raw('COUNT(*) as order_count'),
                DB::raw('SUM(orders.total) as total_amount')
            )
            ->groupBy('orders.sales_user_id', 'users.name')
            ->get()
            ->keyBy('sales_user_id');

        // Current assignable people: owner + sales members.
        $owner = $store->organization->owner;
        $assignable = collect();
        if ($owner) {
            $assignable->push(['id' => $owner->id, 'name' => $owner->name, 'is_owner' => true]);
        }
        $store->users()->wherePivot('role', 'sales')->orderBy('name')->get(['users.id', 'users.name'])
            ->each(function ($u) use ($assignable, $owner) {
                if (!$owner || $u->id !== $owner->id) {
                    $assignable->push(['id' => $u->id, 'name' => $u->name, 'is_owner' => false]);
                }
            });
        $ownerMap = $assignable->pluck('is_owner', 'id');

        $rows = collect();
        $seen = [];

        // People who made sales in the range.
        foreach ($grouped as $salesUserId => $g) {
            $count = (int) $g->order_count;
            $amount = (float) $g->total_amount;
            $rows->push([
                'sales_user_id' => $salesUserId,
                'name' => $g->name,
                'is_owner' => (bool) ($ownerMap[$salesUserId] ?? false),
                'order_count' => $count,
                'total_amount' => round($amount, 2),
                'avg_order_value' => $count > 0 ? round($amount / $count, 2) : 0,
            ]);
            $seen[$salesUserId] = true;
        }

        // Assignable people with no sales in the range → zero rows.
        foreach ($assignable as $p) {
            if (!isset($seen[$p['id']])) {
                $rows->push([
                    'sales_user_id' => $p['id'],
                    'name' => $p['name'],
                    'is_owner' => $p['is_owner'],
                    'order_count' => 0,
                    'total_amount' => 0,
                    'avg_order_value' => 0,
                ]);
            }
        }

        return $rows->sortByDesc('total_amount')->values();
    }

    public function profitLoss(Request $request, Store $store)
    {
        $storeId = $store->id;
        $period = $request->input('period', 'this_month');
        [$startDate, $endDate] = $this->getDateRange($period, $request);

        // Same-length previous period for comparison
        $rangeDays = $startDate->diffInDays($endDate) + 1;
        $prevEnd = $startDate->copy()->subDay()->endOfDay();
        $prevStart = $prevEnd->copy()->subDays($rangeDays - 1)->startOfDay();

        // ==== TAB 1: Margin (orders × products) ====
        // Per line item: revenue = line_total, cost = qty * (saved cost snapshot ?? variant.cost_price ?? product.cost_price)
        $marginRows = OrderItem::where('order_items.store_id', $storeId)
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at') // M4: deleted orders are left out (a join skips the model's soft-delete scope)
            ->whereIn('orders.status', ['confirmed', 'delivered'])
            ->whereBetween('orders.order_date', [$startDate, $endDate])
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->select(
                'order_items.id',
                'products.id as product_id',
                'products.name as product_name',
                'products.sku as product_sku',
                DB::raw('COALESCE(categories.name, "Uncategorised") as category_name'),
                'order_items.qty',
                DB::raw($this->netLineRevenueSql() . ' as revenue'),
                DB::raw('order_items.qty * COALESCE(' . $this->unitCostSql() . ', 0) as cost'),
                DB::raw('CASE WHEN ' . $this->unitCostSql() . ' IS NULL THEN 1 ELSE 0 END as missing_cost'),
            )
            ->get();

        $marginRevenue = (float) $marginRows->sum('revenue');
        $marginCogs = (float) $marginRows->sum('cost');
        $grossMargin = $marginRevenue - $marginCogs;
        $marginPct = $marginRevenue > 0 ? ($grossMargin / $marginRevenue) * 100 : 0;
        $missingCostCount = (int) $marginRows->sum('missing_cost');

        // Aggregate by product
        $byProduct = $marginRows->groupBy('product_id')->map(function ($rows) {
            $rev = (float) $rows->sum('revenue');
            $cost = (float) $rows->sum('cost');
            return [
                'product_id' => $rows->first()->product_id,
                'name' => $rows->first()->product_name,
                'sku' => $rows->first()->product_sku,
                'qty' => (int) $rows->sum('qty'),
                'revenue' => round($rev, 2),
                'cost' => round($cost, 2),
                'margin' => round($rev - $cost, 2),
                'margin_pct' => $rev > 0 ? round((($rev - $cost) / $rev) * 100, 1) : 0,
            ];
        })->values()->sortByDesc('margin')->values();

        $topProducts = $byProduct->take(10);
        $bottomProducts = $byProduct->reverse()->values()->take(10)->values();

        // Aggregate by category
        $byCategory = $marginRows->groupBy('category_name')->map(function ($rows, $name) {
            $rev = (float) $rows->sum('revenue');
            $cost = (float) $rows->sum('cost');
            return [
                'name' => $name,
                'revenue' => round($rev, 2),
                'cost' => round($cost, 2),
                'margin' => round($rev - $cost, 2),
                'margin_pct' => $rev > 0 ? round((($rev - $cost) / $rev) * 100, 1) : 0,
            ];
        })->values()->sortByDesc('margin')->values();

        // Daily margin trend
        $dailyMargin = OrderItem::where('order_items.store_id', $storeId)
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at') // M4: deleted orders are left out (a join skips the model's soft-delete scope)
            ->whereIn('orders.status', ['confirmed', 'delivered'])
            ->whereBetween('orders.order_date', [$startDate, $endDate])
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->select(
                DB::raw('DATE(orders.order_date) as date'),
                DB::raw('SUM(' . $this->netLineRevenueSql() . ') as revenue'),
                DB::raw('SUM(order_items.qty * COALESCE(' . $this->unitCostSql() . ', 0)) as cost'),
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->map(fn ($r) => [
                'date' => $r->date,
                'revenue' => (float) $r->revenue,
                'cost' => (float) $r->cost,
                'margin' => (float) $r->revenue - (float) $r->cost,
            ]);

        // ==== TAB 2: Cash P&L (orders / purchases / expenses) ====
        $cashRevenue = (float) Order::where('store_id', $storeId)
            ->whereIn('status', ['confirmed', 'delivered'])
            ->whereBetween('order_date', [$startDate, $endDate])
            ->sum('total');

        $cashCogs = (float) Purchase::where('store_id', $storeId)
            ->whereBetween('purchase_date', [$startDate, $endDate])
            ->sum('total');

        // Operating expenses for THIS store + org-wide expenses (store_id null)
        $cashOpex = (float) Expense::where('organization_id', $store->organization_id)
            ->where(function ($q) use ($storeId) {
                $q->where('store_id', $storeId)->orWhereNull('store_id');
            })
            ->whereBetween('expense_date', [$startDate, $endDate])
            ->sum('amount');

        $grossProfit = $cashRevenue - $cashCogs;
        $netProfit = $grossProfit - $cashOpex;
        $netMarginPct = $cashRevenue > 0 ? ($netProfit / $cashRevenue) * 100 : 0;

        // Previous period
        $prevRevenue = (float) Order::where('store_id', $storeId)
            ->whereIn('status', ['confirmed', 'delivered'])
            ->whereBetween('order_date', [$prevStart, $prevEnd])
            ->sum('total');
        $prevCogs = (float) Purchase::where('store_id', $storeId)
            ->whereBetween('purchase_date', [$prevStart, $prevEnd])
            ->sum('total');
        $prevOpex = (float) Expense::where('organization_id', $store->organization_id)
            ->where(function ($q) use ($storeId) {
                $q->where('store_id', $storeId)->orWhereNull('store_id');
            })
            ->whereBetween('expense_date', [$prevStart, $prevEnd])
            ->sum('amount');
        $prevNet = $prevRevenue - $prevCogs - $prevOpex;

        // Revenue by day
        $revenueByDay = Order::where('store_id', $storeId)
            ->whereIn('status', ['confirmed', 'delivered'])
            ->whereBetween('order_date', [$startDate, $endDate])
            ->select(DB::raw('DATE(order_date) as date'), DB::raw('SUM(total) as revenue'))
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Expenses by category
        $expensesByCategory = Expense::where('organization_id', $store->organization_id)
            ->where(function ($q) use ($storeId) {
                $q->where('store_id', $storeId)->orWhereNull('store_id');
            })
            ->whereBetween('expense_date', [$startDate, $endDate])
            ->select('category', DB::raw('SUM(amount) as total'))
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();

        // Top suppliers
        $topSuppliers = Purchase::where('store_id', $storeId)
            ->whereBetween('purchase_date', [$startDate, $endDate])
            ->select(
                DB::raw('COALESCE(NULLIF(supplier, ""), "Unspecified") as supplier'),
                DB::raw('SUM(total) as total'),
                DB::raw('COUNT(*) as count'),
            )
            ->groupBy('supplier')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        return Inertia::render('Vendor/Reports/ProfitLoss', [
            'period' => $period,
            'dateRange' => ['from' => $startDate->format('Y-m-d'), 'to' => $endDate->format('Y-m-d')],
            'previousRange' => ['from' => $prevStart->format('Y-m-d'), 'to' => $prevEnd->format('Y-m-d')],
            'margin' => [
                'totals' => [
                    'revenue' => round($marginRevenue, 2),
                    'cogs' => round($marginCogs, 2),
                    'gross_margin' => round($grossMargin, 2),
                    'margin_pct' => round($marginPct, 1),
                    'missing_cost_count' => $missingCostCount,
                ],
                'top_products' => $topProducts,
                'bottom_products' => $bottomProducts,
                'by_category' => $byCategory,
                'daily' => $dailyMargin,
            ],
            'profit' => [
                'totals' => [
                    'revenue' => round($cashRevenue, 2),
                    'cogs' => round($cashCogs, 2),
                    'opex' => round($cashOpex, 2),
                    'gross_profit' => round($grossProfit, 2),
                    'net_profit' => round($netProfit, 2),
                    'net_margin_pct' => round($netMarginPct, 1),
                ],
                'previous' => [
                    'revenue' => round($prevRevenue, 2),
                    'cogs' => round($prevCogs, 2),
                    'opex' => round($prevOpex, 2),
                    'net_profit' => round($prevNet, 2),
                ],
                'revenue_by_day' => $revenueByDay,
                'expenses_by_category' => $expensesByCategory,
                'top_suppliers' => $topSuppliers,
            ],
        ]);
    }

    public function export(Request $request, Store $store, string $type): StreamedResponse
    {
        $storeId = $store->id;

        if ($type === 'inventory') {
            $products = Product::where('store_id', $storeId)->where('status', 'active')->with('category')->get();
            return response()->streamDownload(function () use ($products) {
                $h = fopen('php://output', 'w');
                fputcsv($h, ['Product', 'SKU', 'Category', 'Type', 'Stock', 'Low Stock Threshold', 'Status']);
                foreach ($products as $p) {
                    fputcsv($h, [$p->name, $p->sku, $p->category?->name, $p->type, $p->getTotalStock(), $p->low_stock_threshold, $p->getStockStatus()]);
                }
                fclose($h);
            }, 'inventory-' . BusinessTime::today() . '.csv');
        }

        if ($type === 'sales') {
            [$startDate, $endDate] = $this->getDateRange($request->input('period', 'this_month'), $request);
            $orders = Order::where('store_id', $storeId)
                ->whereIn('status', ['confirmed', 'delivered'])
                ->whereBetween('order_date', [$startDate, $endDate])
                ->with('customer')
                ->get();
            return response()->streamDownload(function () use ($orders) {
                $h = fopen('php://output', 'w');
                fputcsv($h, ['Order #', 'Date', 'Customer', 'Total', 'Payment', 'Status']);
                foreach ($orders as $o) {
                    fputcsv($h, [$o->order_number, $o->order_date->format('Y-m-d'), $o->customer->name, $o->total, $o->payment_method, $o->payment_status]);
                }
                fclose($h);
            }, 'sales-' . BusinessTime::today() . '.csv');
        }

        if ($type === 'salespersons') {
            [$startDate, $endDate] = $this->getDateRange($request->input('period', 'this_month'), $request);
            $rows = $this->salesPersonRows($storeId, $store, $startDate, $endDate);
            return response()->streamDownload(function () use ($rows) {
                $h = fopen('php://output', 'w');
                fputcsv($h, ['Salesperson', 'Role', 'Orders', 'Total Amount', 'Avg Order Value']);
                foreach ($rows as $r) {
                    fputcsv($h, [$r['name'], $r['is_owner'] ? 'Owner' : 'Sales', $r['order_count'], $r['total_amount'], $r['avg_order_value']]);
                }
                fclose($h);
            }, 'salespersons-' . BusinessTime::today() . '.csv');
        }

        if ($type === 'margin') {
            [$startDate, $endDate] = $this->getDateRange($request->input('period', 'this_month'), $request);
            $rows = OrderItem::where('order_items.store_id', $storeId)
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereNull('orders.deleted_at') // M4: deleted orders are left out (a join skips the model's soft-delete scope)
                ->whereIn('orders.status', ['confirmed', 'delivered'])
                ->whereBetween('orders.order_date', [$startDate, $endDate])
                ->join('products', 'products.id', '=', 'order_items.product_id')
                ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
                ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
                ->select(
                    'products.name as product_name',
                    'products.sku as product_sku',
                    DB::raw('COALESCE(categories.name, "Uncategorised") as category_name'),
                    'order_items.qty',
                    DB::raw($this->netLineRevenueSql() . ' as revenue'),
                    DB::raw('order_items.qty * COALESCE(' . $this->unitCostSql() . ', 0) as cost'),
                )
                ->get();

            return response()->streamDownload(function () use ($rows) {
                $h = fopen('php://output', 'w');
                fputcsv($h, ['Product', 'SKU', 'Category', 'Qty', 'Revenue', 'Cost', 'Margin', 'Margin %']);
                foreach ($rows as $r) {
                    $rev = (float) $r->revenue;
                    $cost = (float) $r->cost;
                    $margin = $rev - $cost;
                    $pct = $rev > 0 ? round(($margin / $rev) * 100, 1) : 0;
                    fputcsv($h, [$r->product_name, $r->product_sku, $r->category_name, $r->qty, number_format($rev, 2, '.', ''), number_format($cost, 2, '.', ''), number_format($margin, 2, '.', ''), $pct]);
                }
                fclose($h);
            }, 'margin-' . BusinessTime::today() . '.csv');
        }

        if ($type === 'profit') {
            [$startDate, $endDate] = $this->getDateRange($request->input('period', 'this_month'), $request);

            $revenue = (float) Order::where('store_id', $storeId)
                ->whereIn('status', ['confirmed', 'delivered'])
                ->whereBetween('order_date', [$startDate, $endDate])
                ->sum('total');
            $cogs = (float) Purchase::where('store_id', $storeId)
                ->whereBetween('purchase_date', [$startDate, $endDate])
                ->sum('total');
            $opex = (float) Expense::where('organization_id', $store->organization_id)
                ->where(function ($q) use ($storeId) {
                    $q->where('store_id', $storeId)->orWhereNull('store_id');
                })
                ->whereBetween('expense_date', [$startDate, $endDate])
                ->sum('amount');

            $expensesByCategory = Expense::where('organization_id', $store->organization_id)
                ->where(function ($q) use ($storeId) {
                    $q->where('store_id', $storeId)->orWhereNull('store_id');
                })
                ->whereBetween('expense_date', [$startDate, $endDate])
                ->select('category', DB::raw('SUM(amount) as total'))
                ->groupBy('category')
                ->orderByDesc('total')
                ->get();

            return response()->streamDownload(function () use ($revenue, $cogs, $opex, $expensesByCategory, $startDate, $endDate) {
                $h = fopen('php://output', 'w');
                fputcsv($h, ['Profit & Loss', $startDate->format('Y-m-d') . ' to ' . $endDate->format('Y-m-d')]);
                fputcsv($h, []);
                fputcsv($h, ['Line', 'Amount']);
                fputcsv($h, ['Revenue', number_format($revenue, 2, '.', '')]);
                fputcsv($h, ['Cost of Goods Sold (Purchases)', number_format($cogs, 2, '.', '')]);
                fputcsv($h, ['Gross Profit', number_format($revenue - $cogs, 2, '.', '')]);
                fputcsv($h, ['Operating Expenses', number_format($opex, 2, '.', '')]);
                fputcsv($h, ['Net Profit', number_format($revenue - $cogs - $opex, 2, '.', '')]);
                fputcsv($h, []);
                fputcsv($h, ['Expenses by Category']);
                fputcsv($h, ['Category', 'Amount']);
                foreach ($expensesByCategory as $e) {
                    fputcsv($h, [$e->category, number_format((float) $e->total, 2, '.', '')]);
                }
                fclose($h);
            }, 'profit-loss-' . BusinessTime::today() . '.csv');
        }

        abort(404);
    }

    /**
     * Orders M11: the shop's days, weeks and months (business time zone, IST) - from 00:00 to 05:30 IST "today" is already
     * the new day. The bounds compare as they are with the date columns (order / purchase / expense date hold the shop's
     * day); a timestamp column (created_at, UTC) compares with ->utc() copies of them.
     */
    private function getDateRange(string $period, Request $request): array
    {
        $now = fn () => BusinessTime::now();

        return match ($period) {
            'today' => [$now()->startOfDay(), $now()->endOfDay()],
            'last_7_days' => [$now()->subDays(6)->startOfDay(), $now()->endOfDay()],
            'this_week' => [$now()->startOfWeek(), $now()->endOfWeek()],
            'this_month' => [$now()->startOfMonth(), $now()->endOfMonth()],
            'last_month' => [$now()->subMonth()->startOfMonth(), $now()->subMonth()->endOfMonth()],
            'this_year' => [$now()->startOfYear(), $now()->endOfYear()],
            'custom' => [
                BusinessTime::parse((string) $request->input('from', $now()->startOfMonth()->toDateString()))->startOfDay(),
                BusinessTime::parse((string) $request->input('to', $now()->toDateString()))->endOfDay(),
            ],
            default => [$now()->startOfMonth(), $now()->endOfMonth()],
        };
    }
}
