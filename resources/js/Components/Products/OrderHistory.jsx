import { Link } from '@inertiajs/react';
import Card, { CardHeader } from '@/Components/Card';
import Badge from '@/Components/Badge';
import { useStorePath, useCan } from '@/lib/storePath';

const STATUS = {
    draft: { label: 'Draft', color: 'gray' },
    confirmed: { label: 'Confirmed', color: 'blue' },
    delivered: { label: 'Delivered', color: 'success' },
    cancelled: { label: 'Cancelled', color: 'danger' },
};

function formatDate(dateString) {
    if (!dateString) return '—';
    return new Date(dateString).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

const TH = 'px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider';

/**
 * Order History (G4): the orders that contain this product, newest first, one row per order - as built by the server
 * (ProductController::orderHistory). `history` is null when the user may not read orders: the server sent nothing, so
 * nothing is shown (D-G4-1). The Customer column only when the server sent names (customers.read, D-G4-2); order links
 * only for users who may read orders (checked here too).
 */
export default function OrderHistory({ history }) {
    const url = useStorePath();
    const can = useCan();
    if (!history) return null;

    const orders = history.orders || [];
    const total = history.total_orders ?? orders.length;
    const showCustomers = !!history.show_customers;
    const canLink = can('orders.read');
    const columns = ['Order #', 'Date', 'Status', ...(showCustomers ? ['Customer'] : []), 'Variants', 'Qty', 'Total'];

    return (
        <Card padding={false}>
            <div className="p-6 pb-0">
                <CardHeader title="Order History" />
            </div>

            {!orders.length ? (
                <div className="px-6 pb-6">
                    <p className="text-sm text-gray-400 text-center py-6">
                        This product has not appeared in any orders yet.
                    </p>
                </div>
            ) : (
                <>
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-gray-100" data-order-history>
                            <thead className="bg-gray-50">
                                <tr>
                                    {columns.map((c) => <th key={c} className={TH}>{c}</th>)}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100 bg-white">
                                {orders.map((order) => {
                                    const status = STATUS[order.status] || { label: order.status || '—', color: 'gray' };
                                    const number = `#${order.order_number ?? order.id}`;
                                    return (
                                        <tr key={order.id} className="hover:bg-gray-50/50" data-order-row={order.id}>
                                            <td className="px-5 py-3">
                                                {canLink ? (
                                                    <Link
                                                        href={url(`/orders/${order.id}`)}
                                                        className="text-sm font-medium text-primary-600 hover:text-primary-700"
                                                    >
                                                        {number}
                                                    </Link>
                                                ) : (
                                                    <span className="text-sm font-medium text-gray-700">{number}</span>
                                                )}
                                            </td>
                                            <td className="px-5 py-3 text-sm text-gray-600 whitespace-nowrap">{formatDate(order.order_date)}</td>
                                            <td className="px-5 py-3"><Badge color={status.color}>{status.label}</Badge></td>
                                            {showCustomers && (
                                                <td className="px-5 py-3 text-sm text-gray-700">{order.customer_name || '—'}</td>
                                            )}
                                            <td className="px-5 py-3 text-sm text-gray-500">
                                                {order.variants?.length ? order.variants.join(' · ') : '—'}
                                            </td>
                                            <td className="px-5 py-3 text-sm font-medium text-gray-900">{order.qty || '—'}</td>
                                            <td className="px-5 py-3 text-sm font-semibold text-gray-900">
                                                ₹{Number(order.total || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <div className="border-t border-gray-100 px-5 py-3">
                        <p className="text-xs text-gray-500" data-order-history-count>
                            {total > orders.length
                                ? `Showing the latest ${orders.length} of ${total} orders`
                                : `${total} ${total === 1 ? 'order' : 'orders'}`}
                        </p>
                    </div>
                </>
            )}
        </Card>
    );
}
