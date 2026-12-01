import { Link, router } from '@inertiajs/react';
import Card, { CardHeader } from '@/Components/Card';
import Badge from '@/Components/Badge';
import Button from '@/Components/Button';
import { useStorePath } from '@/lib/storePath';
import { formatChange, movementActor, movementReference, movementTypeLabel } from '@/lib/stockAdjust';

const TYPE_COLORS = {
    opening_balance: 'gray', initial_stock: 'gray', import: 'gray', product_edit: 'blue',
    manual_increase: 'success', manual_decrease: 'danger', purchase: 'primary', purchase_edit: 'primary',
    sale: 'warning', sale_reversal: 'warning', order_edit: 'warning',
};

function formatDate(iso) {
    return iso ? new Date(iso).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—';
}

function formatTime(iso) {
    return iso ? new Date(iso).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) : '';
}

/** Stock movement history of one product (P2): newest first, 20 per page; paging reloads only this list. */
export default function StockHistory({ movements, showVariant = false, canReadPurchases = false, canReadOrders = false }) {
    const url = useStorePath();
    const rows = movements?.data || [];
    const page = movements?.current_page || 1;
    const lastPage = movements?.last_page || 1;

    function goTo(p) {
        router.reload({ only: ['movements'], data: { movements_page: p }, preserveScroll: true, preserveState: true });
    }

    return (
        <Card padding={false}>
            <div className="p-6 pb-0">
                <CardHeader title="Stock History" subtitle="Every change to this product's stock, newest first" />
            </div>

            {rows.length === 0 ? (
                <div className="px-6 pb-6">
                    <p className="text-sm text-gray-400 text-center py-6">No stock changes have been recorded yet.</p>
                </div>
            ) : (
                <>
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-gray-100" data-stock-history>
                            <thead className="bg-gray-50">
                                <tr>
                                    {['Date & time', 'Type', ...(showVariant ? ['Variant'] : []), 'Change', 'Balance', 'Details', 'By'].map((h) => (
                                        <th key={h} className="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100 bg-white">
                                {rows.map((m) => {
                                    const ref = movementReference(m, { canReadPurchases, canReadOrders, path: url });
                                    return (
                                        <tr key={m.id} className="hover:bg-gray-50/50" data-movement={m.id}>
                                            <td className="px-5 py-3 text-sm text-gray-600 whitespace-nowrap">
                                                {formatDate(m.created_at)}
                                                <span className="block text-xs text-gray-400">{formatTime(m.created_at)}</span>
                                            </td>
                                            <td className="px-5 py-3 whitespace-nowrap">
                                                <Badge color={TYPE_COLORS[m.type] || 'gray'}>{movementTypeLabel(m.type)}</Badge>
                                            </td>
                                            {showVariant && (
                                                <td className="px-5 py-3 text-sm text-gray-700 min-w-[6rem]">
                                                    {m.variant_label || '—'}
                                                    {m.variant_deleted && <span className="block text-[11px] font-medium text-red-600">variant deleted</span>}
                                                </td>
                                            )}
                                            <td className={`px-5 py-3 text-sm font-semibold whitespace-nowrap ${m.quantity_change > 0 ? 'text-emerald-600' : 'text-red-600'}`}>
                                                {formatChange(m.quantity_change)}
                                            </td>
                                            <td className="px-5 py-3 text-sm font-medium text-gray-900">{m.balance_after}</td>
                                            <td className="px-5 py-3 text-sm text-gray-700 min-w-[8rem]">
                                                {m.reason_label && <span className="font-medium">{m.reason_label}</span>}
                                                {ref && (
                                                    <span className="block">
                                                        {ref.href
                                                            ? <Link href={ref.href} className="text-primary-600 hover:text-primary-700">{ref.text}</Link>
                                                            : ref.text}
                                                    </span>
                                                )}
                                                {m.note && <span className="block text-xs text-gray-500 whitespace-pre-wrap">{m.note}</span>}
                                                {!m.reason_label && !ref && !m.note && <span className="text-gray-400">—</span>}
                                            </td>
                                            <td className="px-5 py-3 text-sm text-gray-600">{movementActor(m)}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <div className="flex items-center justify-between border-t border-gray-100 px-5 py-3">
                        <p className="text-xs text-gray-500">
                            {movements.from}–{movements.to} of {movements.total} changes
                        </p>
                        {lastPage > 1 && (
                            <div className="flex items-center gap-2">
                                <Button type="button" size="xs" variant="outline" disabled={page <= 1} onClick={() => goTo(page - 1)}>Newer</Button>
                                <span className="text-xs text-gray-500">Page {page} of {lastPage}</span>
                                <Button type="button" size="xs" variant="outline" disabled={page >= lastPage} onClick={() => goTo(page + 1)}>Older</Button>
                            </div>
                        )}
                    </div>
                </>
            )}
        </Card>
    );
}
