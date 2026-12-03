// Offers P6: one offer's orders in the report period, newest first, 25 a page (OfferReportController::orders). Its own
// previous / next links (not Components/Pagination.jsx), keeping the period.
import { Head, Link } from '@inertiajs/react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath, useCan } from '@/lib/storePath';
import Card, { CardHeader, StatCard } from '@/Components/Card';
import Badge from '@/Components/Badge';
import { ArrowLeft, BadgePercent, IndianRupee, ShoppingCart } from 'lucide-react';
import { formatMoney, ordersPageInfo, reportQuery, statusBadge, typeLabel } from '@/lib/offerReport';

const th = 'px-6 py-3 text-xs font-semibold text-gray-500 uppercase tracking-wider';

/** "2026-11-20" -> "20-11-2026" (the stored day as text - no time zone involved). */
const showDate = (day) => (day ? day.split('-').reverse().join('-') : '');

const statusText = (status) => (status ? status.charAt(0).toUpperCase() + status.slice(1) : '');

export default function OfferOrders({ offer, totals = {}, orders = { data: [] }, period = 'this_month', dateRange }) {
    const url = useStorePath();
    const can = useCan();
    const badge = statusBadge(offer.status);
    const info = ordersPageInfo(orders);
    const pageLink = 'rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-600 hover:bg-gray-50';

    return (
        <VendorLayout title="Offer Report">
            <Head title={`${offer.name} - Offer Report`} />

            <Link href={url(`/reports/offers?${reportQuery(period, dateRange)}`)} className="inline-flex items-center gap-1.5 text-sm font-medium text-primary-600 hover:underline mb-4">
                <ArrowLeft className="h-4 w-4" /> Back to the Offer Report
            </Link>

            <div className="mb-6">
                <div className="flex flex-wrap items-center gap-2">
                    <h1 data-offer-name className="text-xl font-semibold text-gray-900">{offer.name}</h1>
                    <Badge color={badge.color}>{badge.label}</Badge>
                </div>
                <p className="mt-1 text-sm text-gray-500">
                    {typeLabel(offer.type)} · {dateRange ? `${showDate(dateRange.from)} to ${showDate(dateRange.to)}` : ''}
                </p>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3 mb-6">
                <StatCard title="Orders" value={Number(totals.orders || 0).toLocaleString('en-IN')} icon={ShoppingCart} color="blue" />
                <StatCard title="Discount Given" value={formatMoney(totals.discount)} icon={BadgePercent} color="primary" />
                <StatCard title="Order Value" value={formatMoney(totals.order_value)} icon={IndianRupee} color="success" />
            </div>

            <Card padding={false}>
                <CardHeader title="Orders" subtitle={info.text} className="px-6 pt-6 pb-0 mb-4" />
                <div className="overflow-x-auto">
                    <table data-offer-orders className="min-w-full divide-y divide-gray-100">
                        <thead>
                            <tr className="bg-gray-50/60">
                                <th className={`${th} text-left`}>Order</th>
                                <th className={`${th} text-left`}>Date</th>
                                <th className={`${th} text-left`}>Customer</th>
                                <th className={`${th} text-left`}>Status</th>
                                <th className={`${th} text-right`}>Discount</th>
                                <th className={`${th} text-right`}>Order Total</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {orders.data.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="px-6 py-12 text-center text-sm text-gray-400">No orders.</td>
                                </tr>
                            ) : orders.data.map((o) => (
                                <tr key={o.order_id} data-offer-order={o.order_id} className="hover:bg-gray-50 transition-colors">
                                    <td className="px-6 py-3 whitespace-nowrap text-sm font-medium">
                                        {can('orders.read')
                                            ? <Link href={url(`/orders/${o.order_id}`)} className="text-primary-600 hover:underline">{o.order_number}</Link>
                                            : <span className="text-gray-900">{o.order_number}</span>}
                                    </td>
                                    <td className="px-6 py-3 whitespace-nowrap text-sm text-gray-600">{showDate(o.order_date)}</td>
                                    <td className="px-6 py-3 text-sm text-gray-700">{o.customer || '—'}</td>
                                    <td className="px-6 py-3 whitespace-nowrap text-sm text-gray-600">{statusText(o.status)}</td>
                                    <td className="px-6 py-3 whitespace-nowrap text-right text-sm font-semibold text-gray-900 tabular-nums">{formatMoney(o.discount)}</td>
                                    <td className="px-6 py-3 whitespace-nowrap text-right text-sm text-gray-700 tabular-nums">{formatMoney(o.total)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                {info.pastEnd ? (
                    <div data-offer-orders-pages className="flex items-center justify-end px-6 py-4 border-t border-gray-100">
                        <Link href={orders.last_page_url} preserveScroll className={pageLink}>Go to the last page</Link>
                    </div>
                ) : orders.last_page > 1 && (
                    <div data-offer-orders-pages className="flex items-center justify-between px-6 py-4 border-t border-gray-100">
                        <span className="text-sm text-gray-500">Page {orders.current_page} of {orders.last_page}</span>
                        <div className="flex gap-2">
                            {orders.prev_page_url && <Link href={orders.prev_page_url} preserveScroll className={pageLink}>Previous</Link>}
                            {orders.next_page_url && <Link href={orders.next_page_url} preserveScroll className={pageLink}>Next</Link>}
                        </div>
                    </div>
                )}
            </Card>
        </VendorLayout>
    );
}
