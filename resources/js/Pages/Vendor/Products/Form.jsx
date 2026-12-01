import { useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import { Plus, Trash2, Copy } from 'lucide-react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath, useCan } from '@/lib/storePath';
import { categoryOptionsFor, newCategoryRequestOptions, NEW_CATEGORY } from '@/lib/newCategory';
import { errorsForVariant, reindexVariantErrors, afterRemove, afterInsert } from '@/lib/variantErrors';
import Card, { CardHeader } from '@/Components/Card';
import Button from '@/Components/Button';
import Label from '@/Components/Label';
import TextInput from '@/Components/TextInput';
import SearchableSelect from '@/Components/SearchableSelect';
import ProductImagesField from '@/Components/Products/ProductImagesField';
import { fromSaved, imageErrors, submitPlan } from '@/lib/productImages';

// Lowest stock the field accepts: 0, or the (negative) stock the form opened with, so a product
// whose stock is already below zero can still be saved. Same rule as ProductController::update().
const stockMin = (original) => Math.min(0, Number(original) || 0);

// Variant fields that show their error right under their own input; any other variant error
// (e.g. a malformed hidden value) is listed at the top of the card so it is never invisible.
const INLINE_VARIANT_FIELDS = ['attributes', 'sku', 'barcode', 'cost_price', 'price', 'stock_qty', 'low_stock_threshold'];

// errors: this variant's errors by field ({ price: '…' }), see errorsForVariant() in lib/variantErrors
// limits: the product price limits sent with the page (ProductPriceLimits::forForm()) - the browser blocks saving above them
export function VariantRow({ variant, index, onChange, onRemove, onDuplicate, errors = {}, limits = {} }) {
    const hasErrors = Object.keys(errors).length > 0;
    const otherErrors = Object.entries(errors).filter(([field]) => !INLINE_VARIANT_FIELDS.includes(field.split('.')[0]));
    const attributeErrors = Object.entries(errors).filter(([field]) => field.split('.')[0] === 'attributes').map(([, msg]) => msg);

    function updateField(field, value) {
        onChange(index, { ...variant, [field]: value });
    }

    function updateAttribute(attrIndex, part, value) {
        const attrs = [...(variant.attributes || [])];
        if (!attrs[attrIndex]) attrs[attrIndex] = { key: '', value: '' };
        attrs[attrIndex] = { ...attrs[attrIndex], [part]: value };
        onChange(index, { ...variant, attributes: attrs });
    }

    function addAttribute() {
        onChange(index, {
            ...variant,
            attributes: [...(variant.attributes || []), { key: '', value: '' }],
        });
    }

    function removeAttribute(attrIndex) {
        const attrs = [...(variant.attributes || [])];
        attrs.splice(attrIndex, 1);
        onChange(index, { ...variant, attributes: attrs });
    }

    return (
        <div
            data-variant-card={index}
            className={`rounded-lg border p-4 space-y-3 ${hasErrors ? 'border-danger-500 bg-red-50/40' : 'border-gray-200 bg-gray-50'}`}
        >
            <div className="flex items-center justify-between">
                <span className="text-sm font-medium text-gray-700">
                    Variant {index + 1}
                    {hasErrors && <span className="ml-2 text-xs font-medium text-danger-500">Please fix the highlighted fields</span>}
                </span>
                <div className="flex items-center gap-3">
                    <button
                        type="button"
                        onClick={() => onDuplicate(index)}
                        className="text-gray-400 hover:text-primary-600 transition"
                        title="Duplicate variant"
                    >
                        <Copy className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => onRemove(index)}
                        className="text-red-400 hover:text-red-600 transition"
                        title="Remove variant"
                    >
                        <Trash2 className="h-4 w-4" />
                    </button>
                </div>
            </div>

            {otherErrors.length > 0 && (
                <ul className="text-sm text-danger-500">
                    {otherErrors.map(([field, msg]) => <li key={field}>{msg}</li>)}
                </ul>
            )}

            {/* Attributes */}
            <div className="space-y-2">
                <Label>Attributes</Label>
                {(variant.attributes || []).map((attr, attrIdx) => (
                    <div key={attrIdx} className="flex items-center gap-2">
                        <input
                            type="text"
                            value={attr.key}
                            onChange={(e) => updateAttribute(attrIdx, 'key', e.target.value)}
                            placeholder="Name (e.g. Color)"
                            className="flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                        />
                        <input
                            type="text"
                            value={attr.value}
                            onChange={(e) => updateAttribute(attrIdx, 'value', e.target.value)}
                            placeholder="Value (e.g. Red)"
                            className="flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                        />
                        <button
                            type="button"
                            onClick={() => removeAttribute(attrIdx)}
                            className="text-gray-400 hover:text-red-500 transition"
                        >
                            <Trash2 className="h-4 w-4" />
                        </button>
                    </div>
                ))}
                <button
                    type="button"
                    onClick={addAttribute}
                    className="text-xs text-primary-600 hover:text-primary-700 font-medium"
                >
                    + Add attribute
                </button>
                {attributeErrors.map((msg) => (
                    <p key={msg} className="text-sm text-danger-500">{msg}</p>
                ))}
            </div>

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <Label>SKU</Label>
                    <TextInput
                        value={variant.sku || ''}
                        onChange={(e) => updateField('sku', e.target.value)}
                        placeholder="VAR-001"
                        error={errors.sku}
                    />
                </div>
                <div>
                    <Label>Barcode</Label>
                    <TextInput
                        value={variant.barcode || ''}
                        onChange={(e) => updateField('barcode', e.target.value)}
                        placeholder="EAN/UPC"
                        error={errors.barcode}
                    />
                </div>
                <div>
                    <Label>Cost (₹)</Label>
                    <TextInput
                        type="number"
                        min="0"
                        max={limits.cost_price_max}
                        step="0.01"
                        value={variant.cost_price || ''}
                        onChange={(e) => updateField('cost_price', e.target.value)}
                        placeholder="0.00"
                        error={errors.cost_price}
                    />
                </div>
                <div>
                    <Label>Price (₹)</Label>
                    <TextInput
                        type="number"
                        min="0"
                        max={limits.selling_price_max}
                        step="0.01"
                        value={variant.price || ''}
                        onChange={(e) => updateField('price', e.target.value)}
                        placeholder="0.00"
                        error={errors.price}
                    />
                </div>
                <div>
                    <Label>Stock Qty</Label>
                    <TextInput
                        type="number"
                        min={stockMin(variant.stock_qty_original)}
                        value={variant.stock_qty || ''}
                        onChange={(e) => updateField('stock_qty', e.target.value)}
                        placeholder="0"
                        error={errors.stock_qty}
                    />
                </div>
                <div>
                    <Label>Low Stock Alert</Label>
                    <TextInput
                        type="number"
                        min="0"
                        value={variant.low_stock_threshold ?? ''}
                        onChange={(e) => updateField('low_stock_threshold', e.target.value)}
                        placeholder="5"
                        error={errors.low_stock_threshold}
                    />
                </div>
            </div>

            <div className="flex items-center gap-2">
                <input
                    id={`default-${index}`}
                    type="checkbox"
                    checked={!!variant.is_default}
                    onChange={(e) => updateField('is_default', e.target.checked)}
                    className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                />
                <label htmlFor={`default-${index}`} className="text-sm text-gray-600">
                    Default variant
                </label>
            </div>
        </div>
    );
}

export default function Form({ product, categories = [], productImages = [], limits = {} }) {
    const url = useStorePath();
    const can = useCan();
    const isEditing = !!product;

    const initialVariants = product?.variants?.map((v) => ({
        id: v.id,
        sku: v.sku || '',
        barcode: v.barcode || '',
        price: v.price || '',
        cost_price: v.cost_price || '',
        stock_qty: v.stock_qty ?? '',
        stock_qty_original: v.stock_qty ?? 0, // stock when the form opened: the server applies only the change
        low_stock_threshold: v.low_stock_threshold ?? '', // keep the saved threshold (blank = none)
        is_default: !!v.is_default,
        attributes: Array.isArray(v.attributes)
            ? v.attributes
            : Object.entries(v.attributes || {}).map(([key, value]) => ({ key, value })),
    })) || [];

    // Images (P5): Main Image first. `touched` stays false until the user changes images - an untouched form sends
    // no image fields, so the server leaves the saved images exactly as they are.
    const [images, setImages] = useState(() => ({ items: fromSaved(productImages), removed: [], touched: false }));

    const { data, setData, post, put, transform, processing, errors, setError, clearErrors } = useForm({
        name: product?.name || '',
        sku: product?.sku || '',
        barcode: product?.barcode || '',
        type: product?.type || 'simple',
        category_id: product?.category_id || '',
        description: product?.description || '',
        cost_price: product?.cost_price || '',
        tax_rate: product?.tax_rate ?? '',
        selling_price: product?.selling_price || '',
        stock_qty: product?.stock_qty ?? '',
        // Edit only: stock when the form opened. The server applies (stock_qty - this) to the CURRENT
        // stock, so orders / purchases saved meanwhile are never overwritten.
        stock_qty_original: product ? (product.stock_qty ?? 0) : null,
        low_stock_threshold: product?.low_stock_threshold ?? 5,
        status: product?.status || 'active',
        variants: initialVariants,
    });

    // "+ Add New Category" only for users with categories.create (the server enforces it too).
    const categoryOptions = categoryOptionsFor(categories, can('categories.create'));

    const selectedCategory = categoryOptions.find((o) => String(o.value) === String(data.category_id)) || null;

    function handleCategoryChange(option) {
        if (!option) {
            setData('category_id', '');
            clearErrors('category_id');
            return;
        }
        if (option.value === NEW_CATEGORY) {
            const name = window.prompt('New category name:');
            if (!name) return;
            // Created -> selected here; refused -> its error shows under Category (see lib/newCategory.js).
            router.post(url('/categories'), { name }, newCategoryRequestOptions({ setData, setError, clearErrors }));
            return;
        }
        setData('category_id', option.value);
        clearErrors('category_id');
    }

    function addVariant() {
        setData('variants', [
            ...data.variants,
            // New variants start with the same default threshold as simple products and Purchase-created variants (5)
            { sku: '', barcode: '', price: '', cost_price: '', stock_qty: '', low_stock_threshold: 5, is_default: false, attributes: [{ key: '', value: '' }] },
        ]);
    }

    function updateVariant(index, updated) {
        const variants = [...data.variants];
        variants[index] = updated;
        setData('variants', variants);
    }

    // Variant errors are keyed by position (variants.<index>.<field>); when cards move, move their errors too.
    function moveVariantErrors(newIndexOf) {
        clearErrors();
        setError(reindexVariantErrors(errors, newIndexOf));
    }

    function removeVariant(index) {
        const variants = [...data.variants];
        variants.splice(index, 1);
        setData('variants', variants);
        moveVariantErrors(afterRemove(index));
    }

    function duplicateVariant(index) {
        const source = data.variants[index];
        const copy = {
            ...source,
            id: undefined, // save as a new variant, not an edit of the original
            stock_qty_original: undefined, // a new variant starts with the stock typed for it
            is_default: false, // avoid two defaults; user can re-check if needed
            attributes: (source.attributes || []).map((attr) => ({ ...attr })),
        };
        const variants = [...data.variants];
        variants.splice(index + 1, 0, copy);
        setData('variants', variants);
        moveVariantErrors(afterInsert(index + 1));
    }

    function handleSubmit(e) {
        e.preventDefault();
        // Images (P5): explicit removals + order; with new files the request is multipart, and an edit then goes as
        // POST with _method=PUT (lib/productImages.js submitPlan). Without files it is JSON, exactly as before.
        const plan = submitPlan({ isEdit: isEditing, touched: images.touched, items: images.items, removed: images.removed });
        transform((formData) => ({ ...formData, ...plan.fields }));
        if (isEditing) {
            (plan.method === 'post' ? post : put)(url(`/products/${product.id}`));
        } else {
            post(url('/products'));
        }
    }

    return (
        <VendorLayout title={isEditing ? 'Edit Product' : 'Add Product'}>
            <Head title={isEditing ? 'Edit Product' : 'Add Product'} />

            <form onSubmit={handleSubmit} className="space-y-6 max-w-3xl">
                {/* Basic info */}
                <Card>
                    <CardHeader title="Basic Information" />
                    <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
                        <div className="sm:col-span-2">
                            <Label required>Product Name</Label>
                            <TextInput
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                placeholder="e.g. Cotton T-Shirt"
                                error={errors.name}
                            />
                        </div>

                        <div>
                            <Label>SKU</Label>
                            <TextInput
                                value={data.sku}
                                onChange={(e) => setData('sku', e.target.value)}
                                placeholder="e.g. TSHIRT-001"
                                error={errors.sku}
                            />
                            <p className="mt-1 text-xs text-gray-400">Auto-generated if left blank.</p>
                        </div>

                        <div>
                            <Label>Barcode</Label>
                            <TextInput
                                value={data.barcode}
                                onChange={(e) => setData('barcode', e.target.value)}
                                placeholder="EAN / UPC / Code128"
                                error={errors.barcode}
                            />
                            <p className="mt-1 text-xs text-gray-400">For order-form scanner. SKU is also accepted.</p>
                        </div>

                        <div>
                            <Label>Category</Label>
                            <SearchableSelect
                                options={categoryOptions}
                                value={selectedCategory}
                                onChange={handleCategoryChange}
                                placeholder="Select category..."
                                isClearable
                                error={errors.category_id}
                            />
                        </div>

                        <div className="sm:col-span-2">
                            <Label>Description</Label>
                            <textarea
                                value={data.description}
                                onChange={(e) => setData('description', e.target.value)}
                                rows={3}
                                placeholder="Describe the product..."
                                className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition resize-none"
                            />
                            {errors.description && (
                                <p className="mt-1 text-sm text-danger-500">{errors.description}</p>
                            )}
                        </div>
                    </div>
                </Card>

                {/* Images (P5) */}
                <Card>
                    <CardHeader title="Images" subtitle="Shown in product lists, orders and purchases" />
                    <ProductImagesField
                        items={images.items}
                        removed={images.removed}
                        onChange={(next) => setImages({ ...next, touched: true })}
                        errors={imageErrors(errors)}
                    />
                </Card>

                {/* Type */}
                <Card>
                    <CardHeader title="Product Type" />
                    <div className="flex gap-6">
                        {['simple', 'variable'].map((t) => (
                            <label key={t} className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="radio"
                                    name="type"
                                    value={t}
                                    checked={data.type === t}
                                    onChange={() => setData('type', t)}
                                    className="h-4 w-4 text-primary-600 border-gray-300 focus:ring-primary-500"
                                />
                                <span className="text-sm font-medium text-gray-700 capitalize">{t}</span>
                            </label>
                        ))}
                    </div>
                    {/* e.g. switching to Simple refused because variants have orders, purchases or stock */}
                    {errors.type && (
                        <p data-error-for="type" className="mt-2 text-sm text-danger-500">{errors.type}</p>
                    )}
                </Card>

                <Card>
                    <CardHeader title="GST" subtitle="Applies to every variant of this product" />
                    <div className="max-w-xs">
                        <Label>GST Rate (%)</Label>
                        <TextInput
                            type="number"
                            min="0"
                            max="100"
                            step="0.01"
                            value={data.tax_rate}
                            onChange={(e) => setData('tax_rate', e.target.value)}
                            placeholder="0"
                            error={errors.tax_rate}
                        />
                        <p className="mt-1 text-xs text-gray-500">Common slabs: 0, 5, 12, 18, 28. Leave 0 for non-GST items.</p>
                    </div>
                </Card>

                {/* Pricing & stock — simple */}
                {data.type === 'simple' && (
                    <Card>
                        <CardHeader title="Pricing & Stock" />
                        <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
                            <div>
                                <Label required>Selling Price (₹)</Label>
                                <TextInput
                                    type="number"
                                    min="0"
                                    max={limits.selling_price_max}
                                    step="0.01"
                                    value={data.selling_price}
                                    onChange={(e) => setData('selling_price', e.target.value)}
                                    placeholder="0.00"
                                    error={errors.selling_price}
                                />
                            </div>

                            <div>
                                <Label>Cost Price (₹)</Label>
                                <TextInput
                                    type="number"
                                    min="0"
                                    max={limits.cost_price_max}
                                    step="0.01"
                                    value={data.cost_price}
                                    onChange={(e) => setData('cost_price', e.target.value)}
                                    placeholder="0.00"
                                    error={errors.cost_price}
                                />
                            </div>

                            <div>
                                <Label required>Stock Quantity</Label>
                                <TextInput
                                    type="number"
                                    min={stockMin(data.stock_qty_original)}
                                    value={data.stock_qty}
                                    onChange={(e) => setData('stock_qty', e.target.value)}
                                    placeholder="0"
                                    error={errors.stock_qty}
                                />
                            </div>

                            <div>
                                <Label>Low Stock Threshold</Label>
                                <TextInput
                                    type="number"
                                    min="0"
                                    value={data.low_stock_threshold}
                                    onChange={(e) => setData('low_stock_threshold', e.target.value)}
                                    placeholder="5"
                                    error={errors.low_stock_threshold}
                                />
                            </div>
                        </div>
                    </Card>
                )}

                {/* Variants — variable */}
                {data.type === 'variable' && (
                    <Card>
                        <CardHeader
                            title="Variants"
                            action={
                                <Button type="button" size="sm" variant="outline" onClick={addVariant}>
                                    <Plus className="h-4 w-4" />
                                    Add Variant
                                </Button>
                            }
                        />

                        {data.variants.length === 0 ? (
                            <p className="text-sm text-gray-400 text-center py-6">
                                No variants yet. Click "Add Variant" to get started.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {data.variants.map((variant, i) => (
                                    <VariantRow
                                        key={i}
                                        variant={variant}
                                        index={i}
                                        onChange={updateVariant}
                                        onRemove={removeVariant}
                                        onDuplicate={duplicateVariant}
                                        errors={errorsForVariant(errors, i)}
                                        limits={limits}
                                    />
                                ))}
                            </div>
                        )}

                        {errors.variants && (
                            <p data-error-for="variants" className="mt-2 text-sm text-danger-500">{errors.variants}</p>
                        )}
                    </Card>
                )}

                {/* Status */}
                <Card>
                    <CardHeader title="Status" />
                    <div className="flex gap-6">
                        {['active', 'draft'].map((s) => (
                            <label key={s} className="flex items-center gap-2 cursor-pointer">
                                <input
                                    type="radio"
                                    name="status"
                                    value={s}
                                    checked={data.status === s}
                                    onChange={() => setData('status', s)}
                                    className="h-4 w-4 text-primary-600 border-gray-300 focus:ring-primary-500"
                                />
                                <span className="text-sm font-medium text-gray-700 capitalize">{s}</span>
                            </label>
                        ))}
                    </div>
                </Card>

                {/* Actions */}
                <div className="flex items-center gap-3">
                    <Button type="submit" loading={processing}>
                        {isEditing ? 'Save Changes' : 'Create Product'}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        href={isEditing ? url(`/products/${product.id}`) : url('/products')}
                    >
                        Cancel
                    </Button>
                </div>
            </form>
        </VendorLayout>
    );
}
