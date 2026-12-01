import { Head, Link, router } from '@inertiajs/react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath, useCan } from '@/lib/storePath';
import Card from '@/Components/Card';
import Badge from '@/Components/Badge';
import Button from '@/Components/Button';
import { inr, formatDate } from '@/lib/purchase';
import { PriceChanges } from '@/Components/Purchases/PurchaseItemCard';
import ProductThumb from '@/Components/Products/ProductThumb';
import { ArrowLeft, Pencil, Trash2, ExternalLink, Receipt } from 'lucide-react';

const typeBadge = (card) => {
    if (card.item_type === 'new_simple') return <Badge color="blue">Simple product · created by this purchase</Badge>;
    if (card.item_type === 'new_variable') return <Badge color="blue">Variable product · created by this purchase</Badge>;
    if (card.item_type === 'existing_simple') return <Badge color="blue">Existing product · stock added by this purchase</Badge>;
    if (card.item_type === 'existing_variable') return <Badge color="blue">Existing variable product · stock added by this purchase</Badge>;
    return <Badge color="gray">Expense</Badge>;
};

export default function PurchaseShow({ purchase, cards = [], canDelete = false }) {
    const url = useStorePath();
    const can = useCan();

    const handleDelete = () => {
        if (!canDelete) return;
        if (!confirm(`Delete this purchase${purchase.supplier ? ` from ${purchase.supplier}` : ''} of ${inr(purchase.total)}?`)) return;
        router.delete(url(`/purchases/${purchase.id}`));
    };

    return (
        <VendorLayout title="Purchase">
            <Head title="Purchase" />

            <div className="max-w-4xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Link href={url('/purchases')} className="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-700">
                        <ArrowLeft className="h-4 w-4" /> Back to Purchases
                    </Link>
                    <div className="flex items-center gap-2">
                        {can('purchases.update') && (
                            <Button href={url(`/purchases/${purchase.id}/edit`)} variant="outline" size="sm">
                                <Pencil className="h-4 w-4" /> Edit
                            </Button>
                        )}
                        {can('purchases.delete') && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={handleDelete}
                                disabled={!canDelete}
                                title={canDelete ? 'Delete purchase' : 'Deletion is temporarily unavailable for purchases with product items'}
                                className={canDelete ? 'text-red-600 hover:bg-red-50' : ''}
                            >
                                <Trash2 className="h-4 w-4" /> Delete
                            </Button>
                        )}
                    </div>
                </div>

                {/* Header */}
                <Card>
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-900">{purchase.supplier || 'Purchase'}</h2>
                            <p className="mt-0.5 text-sm text-gray-500">{formatDate(purchase.purchase_date)}</p>
                        </div>
                        <div className="text-right">
                            <p className="text-xs text-gray-500">Grand total</p>
                            <p className="text-2xl font-bold text-gray-900">{inr(purchase.total)}</p>
                        </div>
                    </div>
                    <dl className="mt-4 grid grid-cols-1 gap-3 border-t border-gray-100 pt-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-xs text-gray-500">Supplier</dt>
                            <dd className="text-gray-900">{purchase.supplier || '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-gray-500">Date</dt>
                            <dd className="text-gray-900">{formatDate(purchase.purchase_date)}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-gray-500">Recorded by</dt>
                            <dd className="text-gray-900">{purchase.recorded_by?.name || '—'}</dd>
                        </div>
                        {purchase.notes && (
                            <div className="sm:col-span-3">
                                <dt className="text-xs text-gray-500">Notes</dt>
                                <dd className="whitespace-pre-line text-gray-900">{purchase.notes}</dd>
                            </div>
                        )}
                    </dl>
                    {!canDelete && (
                        <p className="mt-3 text-[11px] text-gray-400">This purchase has product items, so it can't be deleted for now.</p>
                    )}
                </Card>

                {/* Items */}
                {cards.map((card, i) => {
                    const product = card.product;
                    const variable = ['new_variable', 'existing_variable'].includes(card.item_type);
                    return (
                        <Card key={card.group_no} padding={false}>
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 sm:px-5">
                                <div className="flex min-w-0 flex-wrap items-center gap-2">
                                    {/* P5: a product line shows the product's Main Image (placeholder without one) */}
                                    {card.mode === 'saved_product'
                                        ? <ProductThumb src={card.product_deleted ? null : product?.image} size={40} />
                                        : <Receipt className="h-4 w-4 text-gray-400" />}
                                    <span className="text-sm font-semibold text-gray-800">Item {i + 1}</span>
                                    {typeBadge(card)}
                                </div>
                                {product && !card.product_deleted && (
                                    <Link href={url(`/products/${product.id}`)} className="inline-flex items-center gap-1 text-xs font-medium text-primary-600 hover:text-primary-700">
                                        View in Products <ExternalLink className="h-3 w-3" />
                                    </Link>
                                )}
                            </div>

                            <div className="px-4 py-3 sm:px-5">
                                <p className="text-sm font-medium text-gray-900">
                                    {card.name}
                                    {card.product_archived && (
                                        <span className="ml-2 inline-flex rounded-full bg-amber-100 px-2 py-0.5 align-middle text-[11px] font-medium text-amber-800" data-archived-product>
                                            Archived product
                                        </span>
                                    )}
                                </p>
                                {card.product_deleted && (
                                    <p className="mt-0.5 text-xs font-medium text-red-600">The product of this line has since been deleted from Products.</p>
                                )}
                                {product && !card.product_deleted && (
                                    <p className="mt-0.5 text-xs text-gray-500">
                                        {[
                                            product.category && `Category: ${product.category}`,
                                            product.sku && `SKU: ${product.sku}`,
                                            !variable && product.barcode && `Barcode: ${product.barcode}`,
                                            !variable && product.selling_price != null && `Selling: ${inr(product.selling_price)}`,
                                        ].filter(Boolean).join(' · ')}
                                    </p>
                                )}
                                {card.item_type === 'existing_simple' && (
                                    <div className="mt-1.5"><PriceChanges changes={card.lines?.[0]?.price_changes} /></div>
                                )}
                            </div>

                            <div className="overflow-x-auto">
                                <table className="min-w-full divide-y divide-gray-100 text-sm">
                                    <thead className="bg-gray-50/60">
                                        <tr>
                                            <th className="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-500">{variable ? 'Variant' : 'Item'}</th>
                                            <th className="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-500">Qty</th>
                                            <th className="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-500">Cost / unit</th>
                                            <th className="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-500">GST</th>
                                            <th className="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-500">Total</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {card.lines.map((l) => (
                                            <tr key={l.id}>
                                                <td className="px-4 py-2 text-gray-800">
                                                    {variable ? (l.variant_label || '—') : card.name}
                                                    {variable && l.variant && (
                                                        <span className="block text-[11px] text-gray-500">
                                                            {[l.variant.sku && `SKU ${l.variant.sku}`, l.variant.barcode && `Barcode ${l.variant.barcode}`, `Selling ${inr(l.variant.selling_price)}`].filter(Boolean).join(' · ')}
                                                        </span>
                                                    )}
                                                    {l.variant_deleted && <span className="block text-[11px] font-medium text-red-600">Variant deleted</span>}
                                                    {card.item_type === 'existing_variable' && <div className="mt-0.5"><PriceChanges changes={l.price_changes} /></div>}
                                                </td>
                                                <td className="px-4 py-2 text-right">{l.qty ?? '—' /* an expense line saved without a quantity */}</td>
                                                <td className="px-4 py-2 text-right text-gray-700">{inr(l.cost)}</td>
                                                <td className="px-4 py-2 text-right text-gray-600 whitespace-nowrap">
                                                    {Number(card.gst_percent) > 0 ? <>{Number(card.gst_percent)}% <span className="text-[11px] text-gray-400">({inr(l.gst_amount)})</span></> : '—'}
                                                </td>
                                                <td className="px-4 py-2 text-right font-medium text-gray-900 whitespace-nowrap">{inr(l.total)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    {card.lines.length > 1 && (
                                        <tfoot className="bg-gray-50/60">
                                            <tr>
                                                <td className="px-4 py-2 text-xs font-semibold text-gray-600" colSpan={3}>Item subtotal {inr(card.subtotal)}</td>
                                                <td className="px-4 py-2 text-right text-xs text-gray-600">{inr(card.gst_amount)}</td>
                                                <td className="px-4 py-2 text-right text-sm font-semibold text-gray-900">{inr(card.total)}</td>
                                            </tr>
                                        </tfoot>
                                    )}
                                </table>
                            </div>
                        </Card>
                    );
                })}

                {/* Bill totals */}
                <Card>
                    <div className="ml-auto max-w-xs space-y-1.5 text-sm">
                        <div className="flex justify-between">
                            <span className="text-gray-600">Subtotal</span>
                            <span className="text-gray-900">{inr(purchase.subtotal)}</span>
                        </div>
                        <div className="flex justify-between">
                            <span className="text-gray-600">GST</span>
                            <span className="text-gray-900">{inr(purchase.gst_amount)}</span>
                        </div>
                        <div className="flex justify-between border-t border-gray-200 pt-1.5 text-base font-semibold">
                            <span>Grand total</span>
                            <span className="text-primary-700">{inr(purchase.total)}</span>
                        </div>
                    </div>
                </Card>
            </div>
        </VendorLayout>
    );
}
