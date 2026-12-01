import { Link } from '@inertiajs/react';
import Card, { CardHeader } from '@/Components/Card';
import Badge from '@/Components/Badge';
import { useStorePath } from '@/lib/storePath';
import { inr, formatDate } from '@/lib/purchase';

const LINE_TYPES = {
    created: { label: 'Created', color: 'blue', title: 'This purchase created the product (or this variant)' },
    restock: { label: 'Restock', color: 'success', title: 'This purchase added stock to an existing product' },
};

const percent = (n) => `${Number(n || 0)}%`;

/**
 * Purchase History (P4): the purchase bills that bought this product, newest first (D3), grouped per bill with each
 * of the product's lines on it as its own row (D1) and the variant label stored when the bill was saved (D2).
 * `history` is null when the user may not read purchases - the server sent nothing, so nothing is shown.
 */
export default function PurchaseHistory({ history, showVariant = false }) {
    const url = useStorePath();
    if (!history) return null;

    const bills = history.bills || [];
    const total = history.total_bills ?? bills.length;
    const variantColumn = showVariant || bills.some((b) => (b.lines || []).some((l) => l.variant_label));
    const columns = [...(variantColumn ? ['Variant'] : []), 'Type', 'Qty', 'Unit cost', 'GST %', 'Total'];
    const firstRight = columns.length - 4; // Qty, Unit cost, GST % and Total are right-aligned

    return (
        <Card padding={false}>
            <div className="p-6 pb-0">
                <CardHeader title="Purchase History" subtitle="Purchase bills that added this product, newest first" />
            </div>

            {bills.length === 0 ? (
                <div className="px-6 pb-6">
                    <p className="text-sm text-gray-400 text-center py-6" data-purchase-history-empty>
                        This product has not been bought on any purchase bill yet.
                    </p>
                </div>
            ) : (
                <>
                    <div className="overflow-x-auto">
                        <table className="min-w-full" data-purchase-history>
                            <thead className="bg-gray-50">
                                <tr>
                                    {columns.map((c, i) => (
                                        <th key={c} className={`px-5 py-3 text-xs font-semibold text-gray-500 uppercase tracking-wider ${i >= firstRight ? 'text-right' : 'text-left'}`}>{c}</th>
                                    ))}
                                </tr>
                            </thead>
                            {bills.map((bill) => (
                                <tbody key={bill.id} className="border-t border-gray-100" data-bill={bill.id}>
                                    <tr className="bg-gray-50/60">
                                        <td colSpan={columns.length} className="px-5 py-2.5 text-sm">
                                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                                                <Link href={url(`/purchases/${bill.id}`)} className="font-semibold text-primary-600 hover:text-primary-700">
                                                    Purchase #{bill.number ?? bill.id}
                                                </Link>
                                                <span className="text-gray-600">{formatDate(bill.purchase_date)}</span>
                                                {bill.supplier
                                                    ? <span className="text-gray-800">{bill.supplier}</span>
                                                    : <span className="text-gray-400">No supplier</span>}
                                            </div>
                                        </td>
                                    </tr>
                                    {(bill.lines || []).map((line) => {
                                        const type = LINE_TYPES[line.type] || LINE_TYPES.restock;
                                        return (
                                            <tr key={line.id} data-purchase-line={line.id}>
                                                {variantColumn && <td className="px-5 py-2.5 text-sm text-gray-700">{line.variant_label || '—'}</td>}
                                                <td className="px-5 py-2.5 whitespace-nowrap">
                                                    <span title={type.title}><Badge color={type.color}>{type.label}</Badge></span>
                                                </td>
                                                <td className="px-5 py-2.5 text-right text-sm text-gray-900">{line.qty}</td>
                                                <td className="px-5 py-2.5 text-right text-sm text-gray-700 whitespace-nowrap">{inr(line.cost)}</td>
                                                <td className="px-5 py-2.5 text-right text-sm text-gray-700">{percent(line.gst_percent)}</td>
                                                <td className="px-5 py-2.5 text-right text-sm font-medium text-gray-900 whitespace-nowrap">{inr(line.total)}</td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            ))}
                        </table>
                    </div>
                    <div className="border-t border-gray-100 px-5 py-3">
                        <p className="text-xs text-gray-500" data-purchase-history-count>
                            {total > bills.length
                                ? `Showing the latest ${bills.length} of ${total} bills`
                                : `${total} ${total === 1 ? 'bill' : 'bills'}`}
                        </p>
                    </div>
                </>
            )}
        </Card>
    );
}
