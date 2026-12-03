<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(Request $request, Store $store)
    {
        $storeId = $store->id;
        $now = BusinessTime::now(); // Orders M11: "this month" and "today" are the shop's (IST)

        // F1: every store member opens the dashboard (it is the page after login), but only the data they may see is
        // computed and sent - orders and revenue need orders.read; the customer count, top customers and birthdays /
        // anniversaries customers.read; low stock products.read. A part that is not permitted is left out of `stats`
        // or sent as null, and its query does not run.
        $permissions = $request->user()->permissionsIn($store);
        $canReadOrders = in_array('orders.read', $permissions, true);
        $canReadCustomers = in_array('customers.read', $permissions, true);
        $canReadProducts = in_array('products.read', $permissions, true);

        $stats = [];
        $recentOrders = null;
        if ($canReadOrders) {
            $totalRevenue = Order::where('store_id', $storeId)
                ->whereIn('status', ['confirmed', 'delivered'])
                ->whereMonth('order_date', $now->month)
                ->whereYear('order_date', $now->year)
                ->sum('total');

            $totalOrders = Order::where('store_id', $storeId)
                ->whereIn('status', ['confirmed', 'delivered'])
                ->whereMonth('order_date', $now->month)
                ->whereYear('order_date', $now->year)
                ->count();

            $pendingPayments = Order::where('store_id', $storeId)
                ->where('payment_status', 'pending')
                ->whereIn('status', ['confirmed', 'delivered'])
                ->sum('total');

            $stats = [
                'totalRevenue' => round($totalRevenue, 2),
                'totalOrders' => $totalOrders,
                'pendingPayments' => round($pendingPayments, 2),
                'avgOrderValue' => $totalOrders > 0 ? round($totalRevenue / $totalOrders, 2) : 0,
            ];

            $recentOrders = Order::where('store_id', $storeId)
                ->with('customer:id,name,whatsapp')
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get(['id', 'order_number', 'customer_id', 'total', 'status', 'payment_status', 'order_date']);
        }

        $topCustomers = null;
        $upcomingCelebrations = null;
        if ($canReadCustomers) {
            $stats['totalCustomers'] = Customer::where('store_id', $storeId)->count();

            $topCustomers = Customer::where('store_id', $storeId)
                ->where('total_orders', '>', 0)
                ->orderBy('total_spent', 'desc')
                ->limit(5)
                ->get(['id', 'name', 'whatsapp', 'total_orders', 'total_spent', 'type']);

            // Orders M11: counted from the shop's day, as a plain date like the birthdate / anniversary dates it is compared with
            $upcomingCelebrations = $this->upcomingCelebrations($storeId, BusinessTime::todayDate(), 30, 8);
        }

        return Inertia::render('Vendor/Dashboard', [
            'stats' => $stats,
            'recentOrders' => $recentOrders,
            'lowStockProducts' => $canReadProducts ? $this->lowStockItems($storeId, 5) : null,
            'topCustomers' => $topCustomers,
            'upcomingCelebrations' => $upcomingCelebrations,
        ]);
    }

    /**
     * Low Stock Alerts: simple products AND variants of variable products, lowest stock first, at most $limit rows.
     *  - simple product: its own stock_qty <= its own low_stock_threshold (threshold > 0);
     *  - variant: the VARIANT's stock_qty <= the VARIANT's low_stock_threshold (threshold > 0), one row per variant.
     *    A variable product's parent stock / threshold is never used (its stock lives on the variants).
     * Only active, non-archived products of this store (archived = soft-deleted; whereHas keeps that scope).
     * Rows keep the old keys (id = product id, name, sku, stock_qty, low_stock_threshold) plus variant_id /
     * variant_label (null for simple products). Ties: product name, then product id, then variant id.
     */
    private function lowStockItems(int $storeId, int $limit): array
    {
        $simple = Product::where('store_id', $storeId)
            ->where('status', 'active')
            ->where('type', 'simple')
            ->whereColumn('stock_qty', '<=', 'low_stock_threshold')
            ->where('low_stock_threshold', '>', 0)
            ->orderBy('stock_qty')->orderBy('name')->orderBy('id')
            ->limit($limit)
            ->get(['id', 'name', 'sku', 'stock_qty', 'low_stock_threshold'])
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'stock_qty' => $p->stock_qty,
                'low_stock_threshold' => $p->low_stock_threshold,
                'variant_id' => null,
                'variant_label' => null,
            ]);

        $variants = ProductVariant::where('product_variants.store_id', $storeId)
            ->whereColumn('product_variants.stock_qty', '<=', 'product_variants.low_stock_threshold')
            ->where('product_variants.low_stock_threshold', '>', 0)
            ->whereHas('product', fn ($q) => $q->where('products.store_id', $storeId)
                ->where('products.status', 'active')
                ->where('products.type', 'variable'))
            ->with('product:id,name,sku')
            ->orderBy('product_variants.stock_qty')
            ->orderBy(Product::select('name')->whereColumn('products.id', 'product_variants.product_id'))
            ->orderBy('product_variants.product_id')->orderBy('product_variants.id')
            ->limit($limit)
            ->get(['id', 'product_id', 'sku', 'attributes', 'stock_qty', 'low_stock_threshold'])
            ->map(fn (ProductVariant $v) => [
                'id' => $v->product_id,
                'name' => $v->product->name,
                'sku' => $v->sku ?: $v->product->sku,   // the variant's SKU; the product's when the variant has none
                'stock_qty' => $v->stock_qty,
                'low_stock_threshold' => $v->low_stock_threshold,
                'variant_id' => $v->id,
                'variant_label' => $v->getAttributeLabel(),
            ]);

        $rows = $simple->concat($variants)->all();
        usort($rows, fn ($a, $b) => [$a['stock_qty'], mb_strtolower($a['name']), $a['id'], $a['variant_id'] ?? 0]
            <=> [$b['stock_qty'], mb_strtolower($b['name']), $b['id'], $b['variant_id'] ?? 0]);

        return array_slice($rows, 0, $limit);
    }

    /**
     * Customers whose birthday or anniversary falls within the next $windowDays.
     * Matches on month/day (ignores year), handles year rollover and Feb-29,
     * and returns the soonest events first.
     */
    private function upcomingCelebrations(int $storeId, Carbon $now, int $windowDays, int $limit): array
    {
        $today = $now->copy()->startOfDay();

        $customers = Customer::where('store_id', $storeId)
            ->where(fn ($q) => $q->whereNotNull('birthdate')->orWhereNotNull('anniversary'))
            ->get(['id', 'name', 'whatsapp', 'birthdate', 'anniversary']);

        $events = [];
        foreach ($customers as $c) {
            foreach (['birthday' => $c->birthdate, 'anniversary' => $c->anniversary] as $type => $date) {
                if (!$date) {
                    continue;
                }
                $next = $this->nextOccurrence($date, $today);
                $daysUntil = (int) $today->diffInDays($next);
                if ($daysUntil <= $windowDays) {
                    $events[] = [
                        'customer_id' => $c->id,
                        'name' => $c->name,
                        'whatsapp' => $c->whatsapp,
                        'type' => $type,
                        'date' => $next->toDateString(),
                        'days_until' => $daysUntil,
                    ];
                }
            }
        }

        usort($events, fn ($a, $b) => $a['days_until'] <=> $b['days_until']);

        return array_slice($events, 0, $limit);
    }

    /**
     * The next date (today or later) on which the given day/month recurs.
     * Feb-29 falls back to Feb-28 in non-leap years.
     */
    private function nextOccurrence(Carbon $date, Carbon $today): Carbon
    {
        $month = (int) $date->month;
        $day = (int) $date->day;

        $make = function (int $year) use ($month, $day): Carbon {
            if ($month === 2 && $day === 29 && !Carbon::create($year)->isLeapYear()) {
                return Carbon::create($year, 2, 28)->startOfDay();
            }
            return Carbon::create($year, $month, $day)->startOfDay();
        };

        $candidate = $make($today->year);
        if ($candidate->lt($today)) {
            $candidate = $make($today->year + 1);
        }

        return $candidate;
    }
}
