import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Edit2, ArrowLeft, ArrowUpDown, Archive, ArchiveRestore, Trash2 } from 'lucide-react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath, useCan } from '@/lib/storePath';
import Card, { CardHeader } from '@/Components/Card';
import Badge from '@/Components/Badge';
import Button from '@/Components/Button';
import StockAdjustModal from '@/Components/Products/StockAdjustModal';
import StockHistory from '@/Components/Products/StockHistory';
import PurchaseHistory from '@/Components/Products/PurchaseHistory';
import OrderHistory from '@/Components/Products/OrderHistory';
import PermanentDeleteDialog from '@/Components/Products/PermanentDeleteDialog';
import ProductGallery from '@/Components/Products/ProductGallery';
import { restoreConfirmText } from '@/lib/productArchive';

function StockBar({ qty, threshold = 5 }) {
    if (qty <= 0) {
        return (
            <div className="flex items-center gap-2">
                <span className="h-2.5 w-2.5 rounded-full bg-red-500 flex-shrink-0" />
                <span className="text-sm font-medium text-red-600">Out of stock (0)</span>
            </div>
        );
    }
    if (qty <= threshold) {
        return (
            <div className="flex items-center gap-2">
                <span className="h-2.5 w-2.5 rounded-full bg-amber-500 flex-shrink-0" />
                <span className="text-sm font-medium text-amber-600">Low stock ({qty})</span>
            </div>
        );
    }
    return (
        <div className="flex items-center gap-2">
            <span className="h-2.5 w-2.5 rounded-full bg-emerald-500 flex-shrink-0" />
            <span className="text-sm font-medium text-emerald-600">In stock ({qty})</span>
        </div>
    );
}

function formatDate(dateString) {
    if (!dateString) return '—';
    return new Date(dateString).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

function formatAttributes(attributes) {
    if (!attributes) return '—';
    if (typeof attributes === 'string') {
        try {
            attributes = JSON.parse(attributes);
        } catch {
            return attributes;
        }
    }
    if (Array.isArray(attributes)) {
        return attributes.map((a) => `${a.key}: ${a.value}`).join(', ');
    }
    return Object.entries(attributes)
        .map(([k, v]) => `${k}: ${v}`)
        .join(', ');
}

export default function Show({ product, archived, movements, adjustmentReasons, purchaseHistory = null, orderHistory = null, gallery = [] }) {
    const url = useStorePath();
    const can = useCan();
    const { errors = {} } = usePage().props;
    const isVariable = product.type === 'variable';
    // P3: an archived product's page is read-only - no Edit / Adjust; Restore and Delete permanently need products.delete
    const isArchived = archived ?? !!product.deleted_at;
    // Adjust Stock (P2): only for users who may update products, never on an archived product
    const canAdjust = can('products.update') && !isArchived;
    const [adjustTarget, setAdjustTarget] = useState(null); // { variant: {id, label} | null, currentStock }
    const [deleteTarget, setDeleteTarget] = useState(null);

    function restore() {
        if (!window.confirm(restoreConfirmText(product))) return;
        router.post(url(`/products/${product.id}/restore`), {}, { preserveScroll: true });
    }

    return (
        <VendorLayout title={product.name}>
            <Head title={product.name} />

            {/* Top actions */}
            <div className="mb-6 flex items-center justify-between">
                <Link
                    href={url(isArchived ? '/products?status=archived' : '/products')}
                    className="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-700 transition"
                >
                    <ArrowLeft className="h-4 w-4" />
                    {isArchived ? 'Back to Archived Products' : 'Back to Products'}
                </Link>

                {!isArchived && (
                    <Button href={url(`/products/${product.id}/edit`)} size="sm" variant="outline">
                        <Edit2 className="h-4 w-4" />
                        Edit Product
                    </Button>
                )}
            </div>

            {isArchived && (
                <div className="mb-6 max-w-4xl rounded-xl border border-amber-200 bg-amber-50 px-4 py-3" data-archived-banner>
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="flex min-w-0 gap-2.5">
                            <Archive className="mt-0.5 h-5 w-5 flex-shrink-0 text-amber-600" />
                            <div className="text-sm">
                                <p className="font-semibold text-amber-900">Archived on {formatDate(product.deleted_at)}</p>
                                <p className="text-amber-800">
                                    Hidden from product lists, pickers and stock reports. Its stock, variants, stock history and
                                    past orders and purchases are kept.
                                </p>
                            </div>
                        </div>
                        {can('products.delete') && (
                            <div className="flex flex-shrink-0 gap-2">
                                <Button type="button" size="sm" variant="outline" onClick={restore} data-restore-button>
                                    <ArchiveRestore className="h-4 w-4" />
                                    Restore
                                </Button>
                                <Button type="button" size="sm" variant="danger" onClick={() => setDeleteTarget(product)} data-permanent-delete-button>
                                    <Trash2 className="h-4 w-4" />
                                    Delete permanently
                                </Button>
                            </div>
                        )}
                    </div>
                    {errors.restore && <p className="mt-2 text-sm text-red-700" data-restore-error>{errors.restore}</p>}
                </div>
            )}

            <div className="space-y-6 max-w-4xl">
                {/* Images (P5): the gallery at the top, for active and archived products */}
                <ProductGallery images={gallery} />

                {/* Info card */}
                <Card>
                    <CardHeader title="Product Information" />
                    <div className="grid grid-cols-1 gap-y-4 gap-x-8 sm:grid-cols-2">
                        <div>
                            <p className="text-xs font-medium text-gray-400 uppercase tracking-wider">Name</p>
                            <p className="mt-1 text-sm font-semibold text-gray-900">{product.name}</p>
                        </div>

                        {product.sku && (
                            <div>
                                <p className="text-xs font-medium text-gray-400 uppercase tracking-wider">SKU</p>
                                <p className="mt-1 text-sm font-mono text-gray-700">{product.sku}</p>
                            </div>
                        )}

                        <div>
                            <p className="text-xs font-medium text-gray-400 uppercase tracking-wider">Category</p>
                            <div className="mt-1">
                                {product.category ? (
                                    <Badge color="primary">{product.category.name}</Badge>
                                ) : (
                                    <span className="text-sm text-gray-400">Uncategorized</span>
                                )}
                            </div>
                        </div>

                        <div>
                            <p className="text-xs font-medium text-gray-400 uppercase tracking-wider">Type</p>
                            <div className="mt-1">
                                <Badge color={isVariable ? 'blue' : 'gray'}>
                                    {isVariable ? 'Variable' : 'Simple'}
                                </Badge>
                            </div>
                        </div>

                        <div>
                            <p className="text-xs font-medium text-gray-400 uppercase tracking-wider">Status</p>
                            <div className="mt-1">
                                <Badge color={product.status === 'active' ? 'success' : 'gray'}>
                                    {product.status === 'active' ? 'Active' : 'Draft'}
                                </Badge>
                            </div>
                        </div>

                        {product.description && (
                            <div className="sm:col-span-2">
                                <p className="text-xs font-medium text-gray-400 uppercase tracking-wider">
                                    Description
                                </p>
                                <p className="mt-1 text-sm text-gray-700 whitespace-pre-wrap">
                                    {product.description}
                                </p>
                            </div>
                        )}
                    </div>
                </Card>

                {/* Simple: pricing & stock */}
                {!isVariable && (
                    <Card>
                        <CardHeader title="Pricing & Stock" />
                        <div className="grid grid-cols-1 gap-y-4 gap-x-8 sm:grid-cols-3">
                            <div>
                                <p className="text-xs font-medium text-gray-400 uppercase tracking-wider">
                                    Selling Price
                                </p>
                                <p className="mt-1 text-xl font-bold text-gray-900">
                                    ₹{Number(product.selling_price).toLocaleString('en-IN')}
                                </p>
                            </div>

                            {/* M9: the cost price is only sent to users who may read purchases */}
                            {can('purchases.read') && (
                                <div>
                                    <p className="text-xs font-medium text-gray-400 uppercase tracking-wider">
                                        Cost Price
                                    </p>
                                    <p className="mt-1 text-sm font-semibold text-gray-700">
                                        {product.cost_price
                                            ? `₹${Number(product.cost_price).toLocaleString('en-IN')}`
                                            : '—'}
                                    </p>
                                </div>
                            )}

                            <div>
                                <p className="text-xs font-medium text-gray-400 uppercase tracking-wider mb-1">
                                    Stock
                                </p>
                                <StockBar
                                    qty={product.stock_qty ?? 0}
                                    threshold={product.low_stock_threshold ?? 5}
                                />
                                {product.low_stock_threshold != null && (
                                    <p className="mt-1 text-xs text-gray-400">
                                        Low stock alert at {product.low_stock_threshold} units
                                    </p>
                                )}
                                {canAdjust && (
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        className="mt-2"
                                        onClick={() => setAdjustTarget({ variant: null, currentStock: product.stock_qty ?? 0 })}
                                    >
                                        <ArrowUpDown className="h-3.5 w-3.5" />
                                        Adjust Stock
                                    </Button>
                                )}
                            </div>
                        </div>
                    </Card>
                )}

                {/* Variable: variants table */}
                {isVariable && product.variants?.length > 0 && (
                    <Card padding={false}>
                        <div className="p-6 pb-0">
                            <CardHeader title="Variants" />
                        </div>
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-gray-100">
                                <thead className="bg-gray-50">
                                    <tr>
                                        <th className="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                            Attributes
                                        </th>
                                        <th className="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                            SKU
                                        </th>
                                        <th className="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                            Price
                                        </th>
                                        <th className="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                            Stock
                                        </th>
                                        {canAdjust && (
                                            <th className="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                                Adjust
                                            </th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100 bg-white">
                                    {product.variants.map((variant) => (
                                        <tr key={variant.id} className="hover:bg-gray-50/50">
                                            <td className="px-5 py-3 text-sm text-gray-700">
                                                {formatAttributes(variant.attributes)}
                                                {variant.is_default && (
                                                    <span className="ml-2">
                                                        <Badge color="primary">Default</Badge>
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-5 py-3 text-sm font-mono text-gray-500">
                                                {variant.sku || '—'}
                                            </td>
                                            <td className="px-5 py-3 text-sm font-semibold text-gray-900">
                                                {variant.price != null
                                                    ? `₹${Number(variant.price).toLocaleString('en-IN')}`
                                                    : '—'}
                                            </td>
                                            <td className="px-5 py-3">
                                                <StockBar qty={variant.stock_qty ?? 0} threshold={5} />
                                            </td>
                                            {canAdjust && (
                                                <td className="px-5 py-3">
                                                    <Button
                                                        type="button"
                                                        size="xs"
                                                        variant="outline"
                                                        data-adjust-variant={variant.id}
                                                        onClick={() => setAdjustTarget({
                                                            variant: { id: variant.id, label: formatAttributes(variant.attributes) },
                                                            currentStock: variant.stock_qty ?? 0,
                                                        })}
                                                    >
                                                        <ArrowUpDown className="h-3.5 w-3.5" />
                                                        Adjust
                                                    </Button>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </Card>
                )}

                {/* Purchase history (P4): only sent to users who may read purchases; renders nothing when null */}
                <PurchaseHistory history={purchaseHistory} showVariant={isVariable} />

                {/* Order history (G4): only sent to users who may read orders; renders nothing when null */}
                <OrderHistory history={orderHistory} />

                {/* Stock history (P2); order links only with orders.read (G4) */}
                <StockHistory movements={movements} showVariant={isVariable} canReadPurchases={can('purchases.read')} canReadOrders={can('orders.read')} />
            </div>

            <PermanentDeleteDialog product={deleteTarget} onClose={() => setDeleteTarget(null)} />

            <StockAdjustModal
                target={adjustTarget}
                onClose={() => setAdjustTarget(null)}
                productId={product.id}
                productName={product.name}
                reasons={adjustmentReasons}
            />
        </VendorLayout>
    );
}
