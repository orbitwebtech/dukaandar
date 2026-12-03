<?php

namespace App\Support;

use App\Models\Offer;
use App\Models\Store;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Offers P6: the Offer Report - read-only, worked out when asked from what the orders saved (nothing is stored).
 *
 * Counted orders are the Sales report's: this store's Confirmed / Delivered orders, not deleted, whose order date falls in the
 * period (the shop's calendar, Orders M11). Every rupee of discount is read from the ONE column that holds it, so nothing is
 * counted twice:
 *  - item offers, rewards and order-discount offers: order_offers.discount_amount by kind (the lines' offer amounts and
 *    orders.offer_discount_amount add up to exactly these rows - OrderOfferWriter - and are never added again);
 *  - coupons and manual order discounts: orders.discount_amount, split by coupon_code (an order takes one or the other);
 *  - manual line discounts: order_items.line_discount_amount (a line with one never gets an item offer - R4).
 * Sales per offer = the full total of the orders that used it (R-2): an order with two offers is in both rows, and the summary
 * counts it once. Amounts are as saved on each order (including GST where the shop's prices include it). Money is added in
 * whole paise, so SQLite (tests) and MySQL agree.
 */
final class OfferReport
{
    public const PER_PAGE = 25;

    /** The breakdown's categories, offers first (resources/js/lib/offerReport.js BREAKDOWN uses the same keys). */
    public const BREAKDOWN = ['item_offers', 'rewards', 'order_offers', 'coupons', 'manual_order', 'manual_line'];

    /** As the offer form names the types (resources/js/lib/offers.js OFFER_TYPES). */
    public const TYPE_LABELS = [
        'percent_off' => 'Percentage discount',
        'amount_off' => 'Fixed amount off',
        'buy_x_get_y' => 'Buy X Get Y',
        'order_reward' => 'Special price on order value',
    ];

    public const STATUS_LABELS = ['active' => 'Active', 'inactive' => 'Inactive', 'deleted' => 'Deleted'];

    /**
     * [start, end] of a report period in the shop's time zone - the same periods, read the same way, as the other reports
     * (ReportController::getDateRange(), which stays as it is).
     */
    public static function range(string $period, Request $request): array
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

    /** The summary cards: all sales orders, the orders with an offer (each once), the offers' discount. */
    public function summary(Store $store, CarbonInterface $start, CarbonInterface $end): array
    {
        $sales = $this->counted($store, $start, $end)->selectRaw('COUNT(*) as n, SUM(orders.total) as total')->first();
        $withOffers = $this->counted($store, $start, $end)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('order_offers')->whereColumn('order_offers.order_id', 'orders.id'))
            ->selectRaw('COUNT(*) as n, SUM(orders.total) as total')->first();
        $offerDiscount = self::paise($this->counted($store, $start, $end)->join('order_offers', 'order_offers.order_id', '=', 'orders.id')
            ->sum('order_offers.discount_amount'));
        $salesOrders = (int) $sales->n;
        $offerOrders = (int) $withOffers->n;

        return [
            'salesOrders' => $salesOrders,
            'salesTotal' => self::money(self::paise($sales->total)),
            'offerOrders' => $offerOrders,
            'offerOrdersTotal' => self::money(self::paise($withOffers->total)),
            'offerShare' => $salesOrders > 0 ? round($offerOrders * 100 / $salesOrders, 2) : 0.0,
            'offerDiscount' => self::money($offerDiscount),
            'avgOfferDiscount' => $offerOrders > 0 ? self::money((int) round($offerDiscount / $offerOrders)) : 0.0,
        ];
    }

    /** The six discount categories and their total (see the class doc for why none overlaps another). */
    public function breakdown(Store $store, CarbonInterface $start, CarbonInterface $end): array
    {
        $kinds = $this->counted($store, $start, $end)->join('order_offers', 'order_offers.order_id', '=', 'orders.id')
            ->groupBy('order_offers.kind')->selectRaw('order_offers.kind as kind, SUM(order_offers.discount_amount) as amount')
            ->pluck('amount', 'kind');
        $paise = [
            'item_offers' => self::paise($kinds['item'] ?? 0),
            'rewards' => self::paise($kinds['reward'] ?? 0),
            'order_offers' => self::paise($kinds['order'] ?? 0),
            'coupons' => self::paise($this->counted($store, $start, $end)->whereNotNull('orders.coupon_code')->where('orders.coupon_code', '<>', '')
                ->sum('orders.discount_amount')),
            'manual_order' => self::paise($this->counted($store, $start, $end)
                ->where(fn ($q) => $q->whereNull('orders.coupon_code')->orWhere('orders.coupon_code', ''))->sum('orders.discount_amount')),
            'manual_line' => self::paise($this->counted($store, $start, $end)->join('order_items', 'order_items.order_id', '=', 'orders.id')
                ->sum('order_items.line_discount_amount')),
        ];

        return array_map(fn (int $p) => self::money($p), $paise) + ['total' => self::money(array_sum($paise))];
    }

    /**
     * One row per offer that a counted order used, the biggest discount first: name / type / status (the offer as it is now; a
     * deleted one by its last saved name), orders, units discounted (null when no line carries the offer - an order-discount
     * offer), discount, order value, average discount per order and - for quantity tiers - the orders per tier reached.
     */
    public function rows(Store $store, CarbonInterface $start, CarbonInterface $end): array
    {
        $totals = $this->counted($store, $start, $end)->join('order_offers', 'order_offers.order_id', '=', 'orders.id')
            ->groupBy('order_offers.offer_id')
            ->selectRaw('order_offers.offer_id as offer_id, COUNT(*) as orders, SUM(order_offers.discount_amount) as discount, SUM(orders.total) as order_value')
            ->get();
        if ($totals->isEmpty()) {
            return [];
        }
        $ids = $totals->pluck('offer_id')->map(fn ($id) => (int) $id)->all();

        // units discounted: a percentage / fixed-amount item offer discounts every unit of its lines (their qty - the order saves
        // offer_units only for Buy X Get Y and rewards); Buy X Get Y and rewards count the units they discounted (offer_units)
        $units = $this->counted($store, $start, $end)->join('order_offers', 'order_offers.order_id', '=', 'orders.id')
            ->join('order_items', fn ($join) => $join->on('order_items.order_id', '=', 'orders.id')->on('order_items.order_offer_id', '=', 'order_offers.id'))
            ->groupBy('order_offers.offer_id')
            ->selectRaw("order_offers.offer_id as offer_id, SUM(CASE WHEN order_offers.kind = 'item' AND order_offers.type IN ('percent_off', 'amount_off') "
                . 'THEN order_items.qty ELSE order_items.offer_units END) as units')
            ->pluck('units', 'offer_id');

        $tiers = [];
        $this->counted($store, $start, $end)->join('order_offers', 'order_offers.order_id', '=', 'orders.id')
            ->where('order_offers.kind', 'item')->whereNotNull('order_offers.tier_min') // item rows carry tier_min only for quantity tiers
            ->groupBy('order_offers.offer_id', 'order_offers.tier_min')
            ->selectRaw('order_offers.offer_id as offer_id, order_offers.tier_min as tier_min, COUNT(*) as orders')
            ->get()
            ->each(function ($row) use (&$tiers) {
                $tiers[(int) $row->offer_id][] = ['min_qty' => (int) round((float) $row->tier_min), 'orders' => (int) $row->orders];
            });

        $labels = $this->labels($store, $ids);
        $rows = [];
        foreach ($totals as $t) {
            $id = (int) $t->offer_id;
            $orders = (int) $t->orders;
            $discount = self::paise($t->discount);
            $offerTiers = $tiers[$id] ?? [];
            usort($offerTiers, fn ($a, $b) => $a['min_qty'] <=> $b['min_qty']);
            $rows[] = $labels[$id] + [
                'orders' => $orders,
                'units' => $units->has($id) ? (int) $units[$id] : null,
                'discount' => self::money($discount),
                'order_value' => self::money(self::paise($t->order_value)),
                'avg_discount' => self::money((int) round($discount / $orders)),
                'tiers' => $offerTiers,
            ];
        }
        usort($rows, fn ($a, $b) => [$b['discount'], $b['orders'], $a['name'], $a['offer_id']] <=> [$a['discount'], $a['orders'], $b['name'], $b['offer_id']]);

        return $rows;
    }

    /**
     * The orders page of one offer: its label, its totals in the period and its counted orders, newest first, PER_PAGE a page
     * (the period kept in the page links). Null when this store has neither the offer nor an order that used it.
     */
    public function offerOrders(Store $store, int $offerId, CarbonInterface $start, CarbonInterface $end): ?array
    {
        $label = $this->labels($store, [$offerId])[$offerId] ?? null;
        if ($label === null) {
            return null;
        }
        $used = fn () => $this->counted($store, $start, $end)->join('order_offers', 'order_offers.order_id', '=', 'orders.id')
            ->where('order_offers.offer_id', $offerId);
        $totals = $used()->selectRaw('COUNT(*) as orders, SUM(order_offers.discount_amount) as discount, SUM(orders.total) as order_value')->first();

        /** @var LengthAwarePaginator $page */
        $page = $used()->leftJoin('customers', 'customers.id', '=', 'orders.customer_id') // a deleted customer still shows by name
            ->orderByDesc('orders.order_date')->orderByDesc('orders.id')
            ->select('orders.id', 'orders.order_number', 'orders.order_date', 'customers.name as customer', 'orders.status',
                'order_offers.discount_amount', 'orders.total')
            ->paginate(self::PER_PAGE)->withQueryString();

        return [
            'offer' => $label,
            'totals' => [
                'orders' => (int) $totals->orders,
                'discount' => self::money(self::paise($totals->discount)),
                'order_value' => self::money(self::paise($totals->order_value)),
            ],
            'orders' => [
                'data' => array_map(fn ($row) => [
                    'order_id' => (int) $row->id,
                    'order_number' => $row->order_number,
                    'order_date' => substr((string) $row->order_date, 0, 10),
                    'customer' => $row->customer,
                    'status' => $row->status,
                    'discount' => self::money(self::paise($row->discount_amount)),
                    'total' => self::money(self::paise($row->total)),
                ], $page->items()),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
                'last_page_url' => $page->url($page->lastPage()), // the way back from a page past the end (a bookmark, orders since cancelled)
            ],
        ];
    }

    /** The CSV: the report's rows, in its order. A cell that a spreadsheet would run as a formula is kept as text. */
    public static function csvRows(array $rows): array
    {
        $out = [['Offer', 'Type', 'Status', 'Orders', 'Units discounted', 'Discount given', 'Order value', 'Avg discount per order']];
        foreach ($rows as $row) {
            $out[] = [
                self::csvText($row['name']),
                self::TYPE_LABELS[$row['type']] ?? self::csvText($row['type']),
                self::STATUS_LABELS[$row['status']],
                (string) $row['orders'],
                $row['units'] === null ? '' : (string) $row['units'],
                number_format($row['discount'], 2, '.', ''),
                number_format($row['order_value'], 2, '.', ''),
                number_format($row['avg_discount'], 2, '.', ''),
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ internals

    /** This store's counted orders (raw query: the soft-delete scope is applied by hand). */
    private function counted(Store $store, CarbonInterface $start, CarbonInterface $end)
    {
        return DB::table('orders')
            ->where('orders.store_id', $store->id)
            ->whereIn('orders.status', OfferUsage::COUNTED_STATUSES)
            ->whereNull('orders.deleted_at')
            ->whereBetween('orders.order_date', [$start, $end]);
    }

    /**
     * [offer id => [offer_id, name, type, status]] for $ids: the offer as it is now when this store still has it, else - deleted -
     * its last saved name and type on this store's orders. An id with neither is left out.
     */
    private function labels(Store $store, array $ids): array
    {
        $labels = [];
        foreach (Offer::where('store_id', $store->id)->whereIn('id', $ids)->get(['id', 'name', 'type', 'active']) as $offer) {
            $labels[$offer->id] = ['offer_id' => $offer->id, 'name' => $offer->name, 'type' => $offer->type, 'status' => $offer->active ? 'active' : 'inactive'];
        }
        $gone = array_values(array_diff($ids, array_keys($labels)));
        if ($gone !== []) {
            $last = DB::table('order_offers')->join('orders', 'orders.id', '=', 'order_offers.order_id')
                ->where('orders.store_id', $store->id)->whereIn('order_offers.offer_id', $gone)
                ->groupBy('order_offers.offer_id')->selectRaw('MAX(order_offers.id) as id')->pluck('id');
            foreach (DB::table('order_offers')->whereIn('id', $last)->get(['offer_id', 'name', 'type']) as $row) {
                $labels[(int) $row->offer_id] = ['offer_id' => (int) $row->offer_id, 'name' => $row->name, 'type' => $row->type, 'status' => 'deleted'];
            }
        }

        return $labels;
    }

    private static function csvText(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }

    private static function paise($value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    private static function money(int $paise): float
    {
        return round($paise / 100, 2);
    }
}
