// Offers P6: the Offer Report - the period's offer discounts, the full discount breakdown and one row per offer
// (App\Http\Controllers\Vendor\OfferReportController::index). The period selector is this page's own copy, as on every report.
import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath, useCan } from '@/lib/storePath';
import Card, { CardHeader, StatCard } from '@/Components/Card';
import Button from '@/Components/Button';
import Badge from '@/Components/Badge';
import { BadgePercent, Download, IndianRupee, ShoppingCart, Receipt } from 'lucide-react';
import {
    breakdownRows, formatMoney, offerLinks, reportQuery, shareText, statusBadge, tierText, typeLabel, unitsText,
} from '@/lib/offerReport';

const PERIODS = [
    { value: 'today', label: 'Today' },
    { value: 'last_7_days', label: 'Last 7 Days' },
    { value: 'this_month', label: 'This Month' },
    { value: 'last_month', label: 'Last Month' },
    { value: 'this_year', label: 'This Year' },
    { value: 'custom', label: 'Custom' },
];

function PeriodSelector({ period, dateRange }) {
    const url = useStorePath();
    const [showCustom, setShowCustom] = useState(period === 'custom');
    const [customFrom, setCustomFrom] = useState(dateRange?.from || '');
    const [customTo, setCustomTo] = useState(dateRange?.to || '');

    function selectPeriod(p) {
        if (p === 'custom') {
            setShowCustom(true);
            return;
        }
        setShowCustom(false);
        router.get(url('/reports/offers'), { period: p }, { preserveScroll: true });
    }

    function applyCustom() {
        if (!customFrom || !customTo) return;
        router.get(url('/reports/offers'), { period: 'custom', from: customFrom, to: customTo }, { preserveScroll: true });
    }

    const isCustomActive = period === 'custom' || showCustom;

    return (
        <div className="flex flex-wrap items-center gap-2">
            {PERIODS.map((p) => {
                const active = p.value === 'custom' ? isCustomActive : period === p.value && !showCustom;
                return (
                    <button
                        key={p.value}
                        type="button"
                        onClick={() => selectPeriod(p.value)}
                        className={`px-3 py-1.5 rounded-lg text-sm font-medium transition-colors ${
                            active ? 'bg-primary-500 text-white' : 'bg-white border border-gray-300 text-gray-600 hover:bg-gray-50'
                        }`}
                    >
                        {p.label}
                    </button>
                );
            })}
            {isCustomActive && (
                <div className="flex items-center gap-2 ml-2">
                    <input
                        type="date"
                        value={customFrom}
                        onChange={(e) => setCustomFrom(e.target.value)}
                        max={customTo || undefined}
                        className="rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm text-gray-900 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none"
                    />
                    <span className="text-gray-400 text-sm">to</span>
                    <input
                        type="date"
                        value={customTo}
                        onChange={(e) => setCustomTo(e.target.value)}
                        min={customFrom || undefined}
                        className="rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm text-gray-900 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none"
                    />
                    <Button size="sm" onClick={applyCustom} disabled={!customFrom || !customTo}>
                        Apply
                    </Button>
                </div>
            )}
        </div>
    );
}

const th = 'px-4 py-3 text-xs font-semibold text-gray-500 uppercase tracking-wider';

function Breakdown({ breakdown }) {
    const rows = breakdownRows(breakdown);
    const group = (offer) => rows.filter((r) => r.offer === offer);

    return (
        <Card padding={false}>
            <CardHeader title="Discounts Given" subtitle="Every discount on the period's sales orders" className="px-6 pt-6 pb-0 mb-4" />
            <div className="overflow-x-auto">
                <table data-discount-breakdown className="min-w-full divide-y divide-gray-100">
                    <tbody className="divide-y divide-gray-100">
                        {[[true, 'Offers'], [false, 'Other discounts']].map(([offer, title]) => [
                            <tr key={title} className="bg-gray-50/60">
                                <td colSpan={3} className={`${th} px-6 text-left`}>{title}</td>
                            </tr>,
                            ...group(offer).map((r) => (
                                <tr key={r.key} data-breakdown={r.key}>
                                    <td className="px-6 py-3 text-sm text-gray-700">{r.label}</td>
                                    <td className="px-4 py-3 w-36 whitespace-nowrap text-right text-sm font-semibold text-gray-900 tabular-nums">{formatMoney(r.amount)}</td>
                                    <td className="px-6 py-3 w-48 whitespace-nowrap">
                                        <div className="flex items-center gap-2">
                                            <div className="h-1.5 w-24 rounded-full bg-gray-100 overflow-hidden">
                                                <div className="h-full rounded-full bg-brand-gradient" style={{ width: `${Math.min(100, r.share)}%` }} />
                                            </div>
                                            <span className="text-xs text-gray-400 tabular-nums">{r.share}%</span>
                                        </div>
                                    </td>
                                </tr>
                            )),
                        ])}
                        <tr data-breakdown="total">
                            <td className="px-6 py-3 text-sm font-semibold text-gray-900">All discounts</td>
                            <td className="px-4 py-3 w-36 whitespace-nowrap text-right text-sm font-bold text-gray-900 tabular-nums">{formatMoney(breakdown.total)}</td>
                            <td />
                        </tr>
                    </tbody>
                </table>
            </div>
        </Card>
    );
}

export default function Offers({ summary = {}, breakdown = {}, rows = [], period = 'this_month', dateRange }) {
    const url = useStorePath();
    const can = useCan();
    const query = reportQuery(period, dateRange);

    return (
        <VendorLayout title="Offer Report">
            <Head title="Offer Report" />

            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between mb-6">
                <PeriodSelector period={period} dateRange={dateRange} />
                <a href={url(`/reports/offers/export?${query}`)}>
                    <Button variant="outline" size="sm">
                        <Download className="h-4 w-4" /> Export CSV
                    </Button>
                </a>
            </div>

            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4 mb-2">
                <StatCard title="Offer Discounts" value={formatMoney(summary.offerDiscount)} icon={BadgePercent} color="primary" />
                <StatCard title="Orders with Offers" value={Number(summary.offerOrders || 0).toLocaleString('en-IN')} icon={ShoppingCart} color="blue" />
                <StatCard title="Value of Those Orders" value={formatMoney(summary.offerOrdersTotal)} icon={IndianRupee} color="success" />
                <StatCard title="Avg Offer Discount" value={formatMoney(summary.avgOfferDiscount)} icon={Receipt} color="warning" />
            </div>
            <p data-offer-share className="mb-6 text-sm text-gray-500">
                Orders with an offer: {shareText(summary)}. All sales orders in this period:{' '}
                {formatMoney(summary.salesTotal)} (as in the Sales report).
            </p>

            {/* the offers first, the discount breakdown below - each the full width, so no column is pushed out of view */}
            <div className="space-y-6">
                <div>
                    <Card padding={false}>
                        <CardHeader title="Offers" subtitle={`${rows.length} ${rows.length === 1 ? 'offer' : 'offers'} used in this period`} className="px-6 pt-6 pb-0 mb-4" />
                        <div className="overflow-x-auto">
                            <table data-offer-rows className="min-w-full divide-y divide-gray-100">
                                <thead>
                                    <tr className="bg-gray-50/60">
                                        <th className={`${th} text-left`}>Offer</th>
                                        <th className={`${th} text-right`}>Orders</th>
                                        <th className={`${th} text-right`}>Units</th>
                                        <th className={`${th} text-right`}>Discount</th>
                                        <th className={`${th} text-right`}>Order Value</th>
                                        <th className={`${th} text-right`}>Avg / Order</th>
                                        <th className={`${th} text-right`}><span className="sr-only">Links</span></th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {rows.length === 0 ? (
                                        <tr>
                                            <td colSpan={7} className="px-6 py-12 text-center text-sm text-gray-400">
                                                No order used an offer in this period.
                                            </td>
                                        </tr>
                                    ) : rows.map((row) => {
                                        const badge = statusBadge(row.status);
                                        const links = offerLinks(can, row);
                                        const tiers = tierText(row.tiers);
                                        return (
                                            <tr key={row.offer_id} data-offer-row={row.offer_id} className="hover:bg-gray-50 transition-colors align-top">
                                                <td className="px-4 py-3.5 min-w-[14rem]">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="text-sm font-medium text-gray-900">{row.name}</span>
                                                        <Badge color={badge.color}>{badge.label}</Badge>
                                                    </div>
                                                    <p className="text-xs text-gray-500 mt-0.5">{typeLabel(row.type)}</p>
                                                    {tiers && <p data-offer-tiers className="text-xs text-gray-500 mt-0.5">{tiers}</p>}
                                                </td>
                                                <td className="px-4 py-3.5 whitespace-nowrap text-right text-sm text-gray-700 tabular-nums">{Number(row.orders).toLocaleString('en-IN')}</td>
                                                <td className="px-4 py-3.5 whitespace-nowrap text-right text-sm text-gray-700 tabular-nums">{unitsText(row.units)}</td>
                                                <td className="px-4 py-3.5 whitespace-nowrap text-right text-sm font-semibold text-gray-900 tabular-nums">{formatMoney(row.discount)}</td>
                                                <td className="px-4 py-3.5 whitespace-nowrap text-right text-sm text-gray-700 tabular-nums">{formatMoney(row.order_value)}</td>
                                                <td className="px-4 py-3.5 whitespace-nowrap text-right text-sm text-gray-600 tabular-nums">{formatMoney(row.avg_discount)}</td>
                                                <td className="px-4 py-3.5 whitespace-nowrap text-right text-sm">
                                                    <Link href={url(`/reports/offers/${row.offer_id}?${query}`)} className="font-medium text-primary-600 hover:underline">Orders</Link>
                                                    {links.edit && (
                                                        <Link href={url(`/offers/${row.offer_id}/edit`)} className="ml-3 font-medium text-gray-500 hover:underline">Edit</Link>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </Card>
                </div>

                <Breakdown breakdown={breakdown} />
            </div>

            <ul data-offer-report-notes className="mt-6 space-y-1 text-xs text-gray-500 list-disc pl-5">
                <li>Counts Confirmed and Delivered orders by order date, the same orders as the Sales report. Drafts, cancelled and deleted orders are left out.</li>
                <li>Order value is the full total of the orders that used the offer. An order with several offers is in each of their rows, and counted once above.</li>
                <li>Amounts are as saved on each order: including GST when the shop's prices include it.</li>
                <li>A reward item sold at a special price shows a lower margin on that product in Profit &amp; Loss; the whole order's margin is right.</li>
            </ul>
        </VendorLayout>
    );
}
