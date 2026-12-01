import { Head, Link, router, usePage } from '@inertiajs/react';
import { Package, Plus, Eye, Pencil, Trash2, Upload, Download, Copy, Archive, ArchiveRestore } from 'lucide-react';
import { useState } from 'react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath, useCan } from '@/lib/storePath';
import Badge from '@/Components/Badge';
import Button from '@/Components/Button';
import DataTable from '@/Components/DataTable';
import SearchableSelect from '@/Components/SearchableSelect';
import PermanentDeleteDialog from '@/Components/Products/PermanentDeleteDialog';
import ProductThumb from '@/Components/Products/ProductThumb';
import { archiveConfirmText, restoreConfirmText } from '@/lib/productArchive';
import { exportHref } from '@/lib/productExport';

function formatDate(dateString) {
    if (!dateString) return '—';
    return new Date(dateString).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

const formatCurrency = (v) => '₹' + Number(v || 0).toLocaleString('en-IN');

function StockBadge({ qty, threshold }) {
    if (qty <= 0) return <Badge color="danger">Out of Stock</Badge>;
    if (threshold && qty <= threshold) return <Badge color="warning">Low ({qty})</Badge>;
    return <Badge color="success">In Stock ({qty})</Badge>;
}

export default function Index({ products, categories = [], filters = {} }) {
    const url = useStorePath();
    const can = useCan();
    const { errors = {} } = usePage().props;
    const [search, setSearch] = useState(filters.search || '');
    const [deleteTarget, setDeleteTarget] = useState(null); // archived product being deleted permanently
    const archivedView = filters.status === 'archived'; // P3: its own view, with Restore / Delete permanently

    const categoryOptions = categories.map((c) => ({ value: c.id, label: c.name }));
    const selectedCategory = categoryOptions.find((o) => String(o.value) === String(filters.category_id)) || null;

    function applyFilters(overrides = {}) {
        router.get(url('/products'), { search, status: filters.status || '', category_id: filters.category_id || '', ...overrides }, { preserveState: true, replace: true });
    }

    // Delete = archive (D4): nothing is removed and it can be restored
    function handleArchive(e, product) {
        e.stopPropagation();
        if (!window.confirm(archiveConfirmText(product))) return;
        router.delete(url(`/products/${product.id}`));
    }

    function handleRestore(e, product) {
        e.stopPropagation();
        if (!window.confirm(restoreConfirmText(product))) return;
        router.post(url(`/products/${product.id}/restore`), {}, { preserveScroll: true });
    }

    function handlePermanentDelete(e, product) {
        e.stopPropagation();
        setDeleteTarget(product);
    }

    function handleDuplicate(e, product) {
        e.stopPropagation();
        if (!window.confirm(`Duplicate "${product.name}" as a new draft?`)) return;
        router.post(url(`/products/${product.id}/duplicate`));
    }

    const columns = [
        {
            key: 'name',
            label: 'Product',
            render: (row) => (
                <div className="flex items-center gap-3">
                    {/* P5: Main Image (thumbnail, or the original) - placeholder without images */}
                    <ProductThumb src={row.main_image} size={40} />
                    <div className="min-w-0">
                        <Link href={url(`/products/${row.id}`)} className="text-sm font-semibold text-gray-900 hover:text-primary-600 transition">
                            {row.name}
                        </Link>
                        {row.sku && <p className="text-xs text-gray-400 font-mono mt-0.5">SKU: {row.sku}</p>}
                    </div>
                </div>
            ),
        },
        {
            key: 'category.name',
            label: 'Category',
            hideOnMobile: true,
            render: (row) => row.category ? <Badge color="primary">{row.category.name}</Badge> : <span className="text-gray-400">—</span>,
        },
        {
            key: 'type',
            label: 'Type',
            hideOnMobile: true,
            render: (row) => (
                <Badge color={row.type === 'variable' ? 'blue' : 'gray'}>
                    {row.type === 'variable' ? 'Variable' : 'Simple'}
                </Badge>
            ),
        },
        {
            key: 'selling_price',
            label: 'Price',
            align: 'right',
            render: (row) => {
                if (row.type === 'variable') {
                    const prices = row.variants?.map((v) => Number(v.price)) || [];
                    if (prices.length === 0) return <span className="text-gray-400">—</span>;
                    const min = Math.min(...prices);
                    const max = Math.max(...prices);
                    return <span className="text-sm font-semibold text-gray-900">{min === max ? formatCurrency(min) : `${formatCurrency(min)} – ${formatCurrency(max)}`}</span>;
                }
                return <span className="text-sm font-semibold text-gray-900">{formatCurrency(row.selling_price)}</span>;
            },
        },
        {
            key: 'stock_qty',
            label: 'Stock',
            align: 'center',
            render: (row) => {
                if (row.type === 'variable') {
                    const totalStock = row.variants?.reduce((sum, v) => sum + (v.stock_qty || 0), 0) || 0;
                    const variantCount = row.variants?.length || 0;
                    return (
                        <div>
                            <StockBadge qty={totalStock} threshold={row.low_stock_threshold} />
                            <p className="text-xs text-gray-400 mt-0.5">{variantCount} variant{variantCount !== 1 ? 's' : ''}</p>
                        </div>
                    );
                }
                return <StockBadge qty={row.stock_qty || 0} threshold={row.low_stock_threshold} />;
            },
        },
        {
            key: 'status',
            label: 'Status',
            hideOnMobile: true,
            render: (row) => <Badge color={row.status === 'active' ? 'success' : 'gray'}>{row.status === 'active' ? 'Active' : 'Draft'}</Badge>,
        },
        ...(archivedView ? [{
            key: 'deleted_at',
            label: 'Archived on',
            hideOnMobile: true,
            render: (row) => <span className="text-sm text-gray-600">{formatDate(row.deleted_at)}</span>,
        }] : []),
        {
            key: 'actions',
            label: 'Actions',
            align: 'right',
            sortable: false,
            hideOnMobile: true,
            render: (row) => (
                <div className="inline-flex items-center gap-1" onClick={(e) => e.stopPropagation()}>
                    <Link href={url(`/products/${row.id}`)} className="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-primary-600 transition" title="View">
                        <Eye className="h-4 w-4" />
                    </Link>
                    {archivedView ? (
                        can('products.delete') && (
                            <>
                                <button onClick={(e) => handleRestore(e, row)} className="rounded-lg p-1.5 text-gray-400 hover:bg-emerald-50 hover:text-emerald-600 transition" title="Restore" data-restore={row.id}>
                                    <ArchiveRestore className="h-4 w-4" />
                                </button>
                                <button onClick={(e) => handlePermanentDelete(e, row)} className="rounded-lg p-1.5 text-gray-400 hover:bg-red-50 hover:text-red-600 transition" title="Delete permanently" data-permanent-delete={row.id}>
                                    <Trash2 className="h-4 w-4" />
                                </button>
                            </>
                        )
                    ) : (
                        <>
                            {can('products.update') && (
                                <Link href={url(`/products/${row.id}/edit`)} className="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-primary-600 transition" title="Edit">
                                    <Pencil className="h-4 w-4" />
                                </Link>
                            )}
                            {can('products.create') && (
                                <button onClick={(e) => handleDuplicate(e, row)} className="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-primary-600 transition" title="Duplicate">
                                    <Copy className="h-4 w-4" />
                                </button>
                            )}
                            {can('products.delete') && (
                                <button onClick={(e) => handleArchive(e, row)} className="rounded-lg p-1.5 text-gray-400 hover:bg-amber-50 hover:text-amber-600 transition" title="Archive" data-archive={row.id}>
                                    <Archive className="h-4 w-4" />
                                </button>
                            )}
                        </>
                    )}
                </div>
            ),
        },
    ];

    return (
        <VendorLayout title="Products">
            <Head title="Products" />

            {/* Filter bar */}
            <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-3 flex-1">
                    <div className="relative flex-1 max-w-sm">
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            onKeyDown={(e) => e.key === 'Enter' && applyFilters({ search })}
                            onBlur={() => applyFilters({ search })}
                            placeholder="Search products..."
                            className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition sm:w-56"
                        />
                    </div>
                    <select
                        value={filters.status || ''}
                        onChange={(e) => applyFilters({ status: e.target.value })}
                        className="rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-700 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                    >
                        <option value="">All Statuses</option>
                        <option value="active">Active</option>
                        <option value="draft">Draft</option>
                        <option value="archived">Archived</option>
                    </select>
                    <div className="w-full sm:w-48">
                        <SearchableSelect
                            options={categoryOptions}
                            value={selectedCategory}
                            onChange={(opt) => applyFilters({ category_id: opt ? opt.value : '' })}
                            placeholder="All Categories"
                            isClearable
                        />
                    </div>
                </div>
                <div className="flex items-center gap-2">
                    {can('products.create') && (
                        <Button href={url('/products/import')} size="sm" variant="outline">
                            <Upload className="h-4 w-4" />
                            Import CSV
                        </Button>
                    )}
                    {/* P6: a plain link (not an Inertia visit, no download attribute: a failed export comes back to this
                        list with its message) for the list as shown - its filters, with the search as typed */}
                    {can('products.read') && can('products.create') && (
                        <a
                            href={exportHref(url('/products/export'), { ...filters, search })}
                            className="inline-flex items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium transition-all duration-150 focus:outline-none focus:ring-2 focus:ring-offset-2 border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 hover:border-gray-400 focus:ring-primary-300"
                            data-export-csv
                        >
                            <Download className="h-4 w-4" />
                            Export CSV
                        </a>
                    )}
                    <Button href={url('/products/create')} size="sm">
                        <Plus className="h-4 w-4" />
                        Add Product
                    </Button>
                </div>
            </div>

            {archivedView && (
                <p className="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800" data-archived-view>
                    Archived products are hidden from product lists, pickers and stock reports; their stock, variants, stock history
                    and past orders and purchases are kept. Restore brings a product back as it was. Delete permanently is only
                    possible for a product with no stock that never appeared in an order or on a purchase bill.
                </p>
            )}
            {errors.restore && (
                <p className="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-700" data-restore-error>{errors.restore}</p>
            )}

            <DataTable
                columns={columns}
                data={products?.data || []}
                pagination={products}
                filterUrl={url('/products')}
                filters={filters}
                onRowClick={(row) => router.visit(url(`/products/${row.id}`))}
                emptyIcon={archivedView ? Archive : Package}
                emptyTitle={archivedView ? 'No archived products' : 'No products yet'}
                emptyDescription={archivedView ? 'Products you archive appear here.' : 'Add your first product to start selling.'}
            />

            <PermanentDeleteDialog product={deleteTarget} onClose={() => setDeleteTarget(null)} />
        </VendorLayout>
    );
}
