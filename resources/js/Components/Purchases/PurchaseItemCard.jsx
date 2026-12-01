import { useEffect } from 'react';
import { Link } from '@inertiajs/react';
import { Trash2, Lock, ExternalLink, Package, Receipt, Info, AlertTriangle } from 'lucide-react';
import TextInput from '@/Components/TextInput';
import Label from '@/Components/Label';
import Badge from '@/Components/Badge';
import SearchableSelect from '@/Components/SearchableSelect';
import VariableProductFields from '@/Components/Purchases/VariableProductFields';
import ExistingProductPicker from '@/Components/Purchases/ExistingProductPicker';
import ProductThumb from '@/Components/Products/ProductThumb';
import { cardQty, cardTotals, duplicateConfirmed, existingRowsFor, isExistingVariable, isExpenseCard, isVariableSavedProduct, nameKey, switchToExisting } from '@/Components/Purchases/cardModel';
import { NEW_SIMPLE_PRODUCT_CARDS_ENABLED, NEW_VARIABLE_PRODUCT_CARDS_ENABLED, QTY_MAX, gstOptions, inr } from '@/lib/purchase';
import { useStorePath, useCan } from '@/lib/storePath';

const TYPE_LABELS = { simple: 'New simple', variable: 'New variable', existing: 'Existing product' };

function GstSelect({ value, onChange, error }) {
    return (
        <div>
            <Label>GST (%)</Label>
            <select
                value={value ?? 0}
                onChange={(e) => onChange(e.target.value)}
                className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"
            >
                {gstOptions(value).map((p) => <option key={p} value={p}>{p}%</option>)}
            </select>
            {error && <p className="mt-1 text-xs text-red-600">{error}</p>}
        </div>
    );
}

function TotalsBox({ totals, label }) {
    return (
        <div className="rounded-lg bg-gray-50 border border-gray-200 px-4 py-3 space-y-1">
            <div className="flex justify-between text-sm">
                <span className="text-gray-600">Subtotal{label ? ` (${label})` : ''}</span>
                <span className="text-gray-900">{inr(totals.subtotal)}</span>
            </div>
            <div className="flex justify-between text-sm">
                <span className="text-gray-600">GST</span>
                <span className="text-gray-900">{inr(totals.gst)}</span>
            </div>
            <div className="flex justify-between text-sm font-semibold pt-1 border-t border-gray-200">
                <span>Item total</span>
                <span className="text-primary-700">{inr(totals.total)}</span>
            </div>
        </div>
    );
}

function TypeBadge({ card }) {
    if (card.saved === 'product') {
        if (card.item_type === 'existing_simple') return <Badge color="blue">Existing product · stock added by this purchase</Badge>;
        if (card.item_type === 'existing_variable') return <Badge color="blue">Existing variable product · stock added by this purchase</Badge>;
        return <Badge color="blue">{card.item_type === 'new_variable' ? 'Variable product' : 'Simple product'} · created by this purchase</Badge>;
    }
    if (card.addToProduct && card.productType === 'existing') {
        return <Badge color="primary">Existing product</Badge>;
    }
    if (card.addToProduct) {
        return <Badge color="primary">New {card.productType} product{card.saved === 'expense' ? ' (converting)' : ''}</Badge>;
    }
    return <Badge color="gray">Expense</Badge>;
}

/**
 * A product with this name already exists in the store: buy that product instead (Phase 6c), or
 * explicitly confirm creating a separate product with the same name (names are labels; SKU is the
 * identifier). The confirmation travels to the server as allow_duplicate_name.
 */
function DuplicateNameNotice({ matches, canSwitch, confirmed, onUse, onSeparate, onUndo }) {
    if (confirmed) {
        return (
            <div className="mt-2 flex flex-wrap items-start justify-between gap-2 rounded-lg border border-primary-200 bg-primary-50/60 p-3" data-duplicate-confirmed="">
                <p className="text-xs text-primary-900">
                    <span className="block text-sm font-medium">A separate product with this name will be created.</span>
                    It gets its own SKU (generated if you leave SKU empty), so the products can be told apart by SKU.
                </p>
                <button type="button" onClick={onUndo} className="shrink-0 rounded px-2 py-1 text-xs font-medium text-primary-700 hover:bg-primary-100">Undo</button>
            </div>
        );
    }

    return (
        <div className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3" data-duplicate-notice="">
            <p className="flex items-start gap-1.5 text-sm font-medium text-amber-900">
                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                {matches.length === 1 ? 'A product with this name already exists in this store.' : 'Products with this name already exist in this store.'}
            </p>
            <ul className="mt-2 space-y-2">
                {matches.map((p) => (
                    <li key={p.id} className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-white/70 px-3 py-2 ring-1 ring-inset ring-amber-100">
                        <span className="min-w-0 text-xs text-gray-700">
                            <span className="block text-sm font-semibold text-gray-900">{p.name}</span>
                            {[
                                p.type === 'variable' ? `Variable product · ${p.variants?.length || 0} variants` : 'Simple product',
                                p.sku && `SKU ${p.sku}`,
                                p.type !== 'variable' && `Stock ${p.stock_qty}`,
                                p.status !== 'active' && `Inactive (${p.status})`,
                            ].filter(Boolean).join(' · ')}
                        </span>
                        {canSwitch && (
                            <button
                                type="button"
                                onClick={() => onUse(p)}
                                className="shrink-0 rounded-lg bg-primary-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-700"
                            >
                                Use Existing Product Instead
                            </button>
                        )}
                    </li>
                ))}
            </ul>
            <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
                <p className="text-[11px] text-amber-800">
                    {canSwitch
                        ? 'Switching keeps the GST and the quantities / costs that still apply; you can review everything before saving.'
                        : 'This saved line can’t switch to an existing product. To add stock to it, keep this line as an expense and add a new item with “Existing product”.'}
                </p>
                <button
                    type="button"
                    onClick={onSeparate}
                    className="shrink-0 rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100"
                >
                    Create as a Separate Product
                </button>
            </div>
        </div>
    );
}

/** What a saved existing-product line did to the product's prices (read-only). */
export function PriceChanges({ changes }) {
    if (!changes) return null;
    const prevCost = changes.previous_cost_price != null ? inr(changes.previous_cost_price) : 'not set';
    return (
        <ul className="space-y-0.5 text-[11px] text-gray-600">
            <li>
                Cost price: {changes.cost_price_updated
                    ? <>updated from {prevCost} to this purchase's cost when it was first saved</>
                    : <>kept at {prevCost} (not updated by this purchase)</>}
            </li>
            <li>
                Selling price: {changes.new_selling_price != null
                    ? <>updated {changes.previous_selling_price != null ? inr(changes.previous_selling_price) : 'not set'} → {inr(changes.new_selling_price)}</>
                    : 'not changed by this purchase'}
            </li>
        </ul>
    );
}

/** Existing product: picker; for a simple product (6a) the stock preview, for a variable one (6b) the variant grid. */
function ExistingProductFields({ card, onChange, errors, limits }) {
    const p = card.existing;
    const qty = Number(card.qty) || 0;

    const select = (product) => onChange(product.type === 'variable'
        ? { existing: product, name: product.name, existingRows: existingRowsFor(product) }
        : { existing: product, name: product.name, existingRows: [], cost: card.cost === '' || card.cost == null ? (product.cost_price ?? '') : card.cost });

    return (
        <div className="space-y-3">
            <div>
                <Label required>Product</Label>
                <ExistingProductPicker value={p} onSelect={select} onClear={() => onChange({ existing: null, existingRows: [] })} error={errors.product_id} />
            </div>
            {p?.type === 'variable' && <ExistingVariantsGrid card={card} onChange={onChange} errors={errors} limits={limits} />}
            {p && p.type !== 'variable' && (
                <p className="text-sm text-gray-700">
                    Stock now <strong>{p.stock_qty}</strong> → after this purchase <strong className="text-primary-700">{p.stock_qty + qty}</strong>
                    <span className="ml-1 text-[11px] text-gray-400">(as of when you picked it)</span>
                </p>
            )}
        </div>
    );
}

/**
 * Existing variants of an existing variable product (Phase 6b): per variant qty (blank / 0 = skip),
 * cost, "update cost price" (on by default) and an optional new selling price. No variants are created.
 * Product price limits: the new selling price, and the cost while "Update cost" is ticked (it becomes the variant's cost price).
 */
function ExistingVariantsGrid({ card, onChange, errors, limits = {} }) {
    const can = useCan();
    const canChangeSelling = can('products.update');
    const rows = card.existingRows || [];
    const buying = rows.filter((r) => Number(r.qty) > 0).length;
    const setRow = (i, patch) => onChange({ existingRows: rows.map((r, idx) => (idx === i ? { ...r, ...patch } : r)) });
    const cell = (i, f) => errors[`variants.${i}.${f}`];
    const money = (v) => (v != null ? inr(v) : '—');
    // minWidth gives the column a real minimum: a bare `w-full` input counts as 0 wide when the
    // table sizes its columns, which let the table squeeze every column instead of scrolling.
    // scroll-mb keeps a focused input clear of the sticky bill-total bar at the bottom of the form
    // (the bar is taller on phones, where its totals and buttons stack).
    const input = (i, f, minWidth, props) => (
        <>
            <input
                {...props}
                value={rows[i][f] ?? ''}
                onChange={(e) => setRow(i, { [f]: e.target.value })}
                className={`w-full ${minWidth} scroll-mb-56 sm:scroll-mb-40 rounded-lg border px-2 py-1.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 disabled:bg-gray-100 disabled:text-gray-400 ${cell(i, f) ? 'border-danger-500' : 'border-gray-300'}`}
            />
            {cell(i, f) && <p className="mt-0.5 text-[10px] text-danger-500">{cell(i, f)}</p>}
        </>
    );

    return (
        <div className="space-y-3">
            <div className="max-w-[12rem]">
                <GstSelect value={card.gst_percent} onChange={(v) => onChange({ gst_percent: v })} error={errors.gst_percent} />
            </div>
            {rows.length === 0 ? (
                <p className="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-inset ring-amber-200">This product has no variants to purchase. Add variants in Products first.</p>
            ) : (
                <div className="overflow-x-auto rounded-lg border border-gray-200">
                    <table className="min-w-full divide-y divide-gray-100 text-sm">
                        <thead className="bg-gray-50/60">
                            <tr>
                                {['Variant', 'SKU', 'Barcode', 'Stock', 'Cost now', 'Selling now', 'Qty', 'Cost / unit (₹)', 'Update cost', 'New selling (₹)'].map((h, n) => (
                                    <th key={h} className={`px-3 py-2 text-xs font-semibold uppercase text-gray-500 whitespace-nowrap ${h === 'Update cost' ? 'text-center' : 'text-left'} ${n === 0 ? 'sticky left-0 z-[1] bg-gray-50' : ''}`}>{h}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {rows.map((r, i) => {
                                const skipped = !(Number(r.qty) > 0);
                                // Opaque version of the row tint for the sticky Variant cell (it slides over the other cells).
                                const stickyBg = r.matched ? 'bg-primary-50' : skipped ? 'bg-gray-50' : 'bg-white';
                                return (
                                    <tr key={r.variant_id} data-variant-row={r.variant_id} className={r.matched ? 'bg-primary-50/50' : skipped ? 'bg-gray-50/40' : ''}>
                                        <td className={`sticky left-0 z-[1] px-3 py-2 whitespace-nowrap font-medium text-gray-800 ${stickyBg}`}>
                                            {r.label || '—'}
                                            {r.matched && <span className="block text-[10px] font-medium text-primary-600">scanned</span>}
                                            {cell(i, 'variant_id') && <span className="block text-[10px] text-danger-500">{cell(i, 'variant_id')}</span>}
                                        </td>
                                        <td className="px-3 py-2 text-xs text-gray-600 whitespace-nowrap">{r.sku || '—'}</td>
                                        <td className="px-3 py-2 text-xs text-gray-600 whitespace-nowrap">{r.barcode || '—'}</td>
                                        <td className="px-3 py-2 text-xs text-gray-600 whitespace-nowrap">
                                            {skipped ? r.stock_qty : <>{r.stock_qty} → <strong className="text-primary-700">{r.stock_qty + Number(r.qty)}</strong></>}
                                        </td>
                                        <td className="px-3 py-2 text-xs text-gray-600 whitespace-nowrap">{money(r.cost_price)}</td>
                                        <td className="px-3 py-2 text-xs text-gray-600 whitespace-nowrap">{money(r.current_selling_price)}</td>
                                        <td className="px-3 py-2">{input(i, 'qty', 'min-w-[5rem]', { type: 'number', min: '0', step: '1', placeholder: '0' })}</td>
                                        <td className="px-3 py-2">{input(i, 'cost', 'min-w-[7rem]', { type: 'number', min: '0', max: r.update_cost_price ? limits.product_cost_max : undefined, step: '0.01' })}</td>
                                        <td className="px-3 py-2 text-center">
                                            <input
                                                type="checkbox"
                                                aria-label={`Update cost price of ${r.label}`}
                                                checked={!!r.update_cost_price}
                                                onChange={(e) => setRow(i, { update_cost_price: e.target.checked })}
                                                className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                                            />
                                        </td>
                                        <td className="px-3 py-2">{input(i, 'selling_price', 'min-w-[7rem]', { type: 'number', min: '0', max: limits.selling_price_max, step: '0.01', placeholder: 'keep', disabled: !canChangeSelling })}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
            {errors.variants && <p className="text-xs text-danger-500">{errors.variants}</p>}
            <p className="text-xs text-gray-600"><strong>{buying}</strong> of {rows.length} variants will be purchased. Leave the quantity blank or 0 to skip a variant.</p>
            <ul className="space-y-0.5 text-[11px] text-gray-500">
                <li>Ticked “Update cost” sets that variant's cost price to the cost entered; unticked keeps it. The purchase always records the cost entered.</li>
                <li>{canChangeSelling ? 'New selling price is optional; blank keeps the current price.' : "You don't have permission to change selling prices; current prices are kept."}</li>
                <li>GST here is from the supplier's bill. The product's own GST rate ({Number(card.existing?.tax_rate)}%) is not changed. No new variants are created here.</li>
            </ul>
        </div>
    );
}

function ExistingProductPriceFields({ card, onChange, errors, limits = {} }) {
    const can = useCan();
    const canChangeSelling = can('products.update');
    const p = card.existing;
    if (!p) return null;
    const current = (v) => (v != null ? inr(v) : 'not set');

    return (
        <div className="space-y-3 rounded-lg border border-gray-200 bg-gray-50/60 p-3">
            <div className="flex items-start gap-2">
                <input
                    id={`update-cost-${card._key}`}
                    type="checkbox"
                    checked={!!card.update_cost_price}
                    onChange={(e) => onChange({ update_cost_price: e.target.checked })}
                    className="mt-0.5 h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                />
                <label htmlFor={`update-cost-${card._key}`} className="cursor-pointer text-sm text-gray-700">
                    <span className="font-medium">Update product cost price</span>
                    <span className="block text-[11px] text-gray-500">
                        {card.update_cost_price
                            ? <>Cost price changes from {current(p.cost_price)} to {inr(card.cost)}.</>
                            : <>Cost price stays {current(p.cost_price)}.</>}
                        {' '}This purchase always records {inr(card.cost)} per unit.
                    </span>
                </label>
            </div>
            <div className="max-w-xs">
                <Label>New selling price (₹) <span className="font-normal text-gray-400">optional</span></Label>
                <TextInput
                    type="number"
                    min="0"
                    max={limits.selling_price_max}
                    step="0.01"
                    value={card.selling_price ?? ''}
                    disabled={!canChangeSelling}
                    onChange={(e) => onChange({ selling_price: e.target.value })}
                    placeholder={`Current ${current(p.selling_price)} · blank keeps it`}
                    error={errors.selling_price}
                />
                {!canChangeSelling && <p className="mt-1 text-[11px] text-gray-500">You don't have permission to change selling prices; the current price is kept.</p>}
            </div>
            <p className="text-[11px] text-gray-500">GST here is from the supplier's bill. The product's own GST rate ({Number(p.tax_rate)}%) is not changed.</p>
        </div>
    );
}

/** Read-only product details + the only editable fields (qty, cost, GST) for a saved product card. */
function SavedProductBody({ card, onChange, errors }) {
    const url = useStorePath();
    const p = card.product;
    const variable = isVariableSavedProduct(card);
    const existing = card.item_type === 'existing_simple';
    const existingVariable = card.item_type === 'existing_variable';

    return (
        <div className="space-y-4">
            <div className="rounded-lg border border-blue-100 bg-blue-50/50 p-4">
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <ProductThumb src={card.product_deleted ? null : p?.image} size={40} /* P5: Main Image, display only */ />
                    <div className="mr-auto min-w-0">
                        <p className="text-sm font-semibold text-gray-900">
                            {p?.name || card.name}
                            {card.product_archived && (
                                <span className="ml-2 inline-flex rounded-full bg-amber-100 px-2 py-0.5 align-middle text-[11px] font-medium text-amber-800" data-archived-product>
                                    Archived product
                                </span>
                            )}
                        </p>
                        {card.product_deleted ? (
                            <p className="mt-0.5 text-xs font-medium text-red-600">This product has been deleted from Products.</p>
                        ) : (
                            <dl className="mt-1 grid grid-cols-2 gap-x-6 gap-y-0.5 text-xs text-gray-600 sm:grid-cols-4">
                                <div><dt className="inline text-gray-400">Category: </dt><dd className="inline">{p?.category || '—'}</dd></div>
                                <div><dt className="inline text-gray-400">SKU: </dt><dd className="inline">{p?.sku || '—'}</dd></div>
                                {!variable && <div><dt className="inline text-gray-400">Barcode: </dt><dd className="inline">{p?.barcode || '—'}</dd></div>}
                                {!variable && <div><dt className="inline text-gray-400">Selling: </dt><dd className="inline">{p?.selling_price != null ? inr(p.selling_price) : '—'}</dd></div>}
                                {existing && <div><dt className="inline text-gray-400">Stock now: </dt><dd className="inline">{p?.stock_qty ?? '—'}</dd></div>}
                                {existing && p?.status && p.status !== 'active' && <div><dt className="inline text-gray-400">Status: </dt><dd className="inline">{p.status}</dd></div>}
                            </dl>
                        )}
                        {existing && <div className="mt-1.5"><PriceChanges changes={card.lines?.[0]?.price_changes} /></div>}
                    </div>
                    {p && !card.product_deleted && (
                        <Link href={url(`/products/${p.id}`)} className="inline-flex items-center gap-1 text-xs font-medium text-primary-600 hover:text-primary-700">
                            View in Products <ExternalLink className="h-3 w-3" />
                        </Link>
                    )}
                </div>
                <p className="mt-2 flex items-center gap-1 text-[11px] text-gray-500">
                    <Lock className="h-3 w-3" /> Product details are edited in Products. Here you can change quantity, cost and GST of this purchase line.
                </p>
            </div>

            {variable ? (
                <div className="space-y-3">
                    <div className="max-w-[12rem]">
                        <GstSelect value={card.gst_percent} onChange={(v) => onChange({ gst_percent: v })} error={errors.gst_percent} />
                    </div>
                    <div className="overflow-x-auto rounded-lg border border-gray-200">
                        <table className="min-w-full divide-y divide-gray-100 text-sm">
                            <thead className="bg-gray-50/60">
                                <tr>
                                    {['Variant', 'SKU', 'Barcode', 'Selling', 'Qty*', 'Cost / unit (₹)*'].map((h) => (
                                        <th key={h} className="px-2 py-2 text-left text-xs font-semibold uppercase text-gray-500 whitespace-nowrap">{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {card.lines.map((l, i) => (
                                    <tr key={l.id}>
                                        <td className="px-2 py-1.5 whitespace-nowrap font-medium text-gray-800">
                                            {l.variant_label || '—'}
                                            {l.variant_deleted && <span className="block text-[10px] font-medium text-red-600">variant deleted</span>}
                                            {existingVariable && l.variant && <span className="block text-[10px] font-normal text-gray-500">Stock now: {l.variant.stock_qty}</span>}
                                            {existingVariable && <div className="font-normal"><PriceChanges changes={l.price_changes} /></div>}
                                        </td>
                                        <td className="px-2 py-1.5 text-xs text-gray-600">{l.variant?.sku || '—'}</td>
                                        <td className="px-2 py-1.5 text-xs text-gray-600">{l.variant?.barcode || '—'}</td>
                                        <td className="px-2 py-1.5 text-xs text-gray-600">{l.variant ? inr(l.variant.selling_price) : '—'}</td>
                                        {['qty', 'cost'].map((f) => (
                                            <td key={f} className="px-2 py-1.5 w-28">
                                                <input
                                                    type="number"
                                                    min={f === 'qty' ? '1' : '0'}
                                                    step={f === 'qty' ? '1' : '0.01'}
                                                    value={l[f] ?? ''}
                                                    onChange={(e) => onChange({ lines: card.lines.map((x, idx) => (idx === i ? { ...x, [f]: e.target.value } : x)) })}
                                                    className={`w-full rounded-lg border px-2 py-1.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500 ${errors[`lines.${i}.${f}`] ? 'border-danger-500' : 'border-gray-300'}`}
                                                />
                                                {errors[`lines.${i}.${f}`] && <p className="mt-0.5 text-[10px] text-danger-500">{errors[`lines.${i}.${f}`]}</p>}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            ) : (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <Label required>Qty</Label>
                        <TextInput type="number" min="1" value={card.qty ?? ''} onChange={(e) => onChange({ qty: e.target.value })} error={errors.qty} />
                    </div>
                    <div>
                        <Label required>Cost / unit (₹)</Label>
                        <TextInput type="number" min="0" step="0.01" value={card.cost ?? ''} onChange={(e) => onChange({ cost: e.target.value })} error={errors.cost} />
                    </div>
                    <GstSelect value={card.gst_percent} onChange={(v) => onChange({ gst_percent: v })} error={errors.gst_percent} />
                </div>
            )}
            <p className="text-[11px] text-gray-500">Changing the quantity adjusts this product's stock by the difference (stock may go negative).</p>
        </div>
    );
}

// limits: the product price limits sent with the page (ProductPriceLimits::forPurchaseForm()) - the browser blocks saving
// a selling price above them, and a cost that becomes a product's cost price (new product; existing one with "Update cost" ticked)
export default function PurchaseItemCard({ card, index, onChange, onRemove, errors = {}, categories = [], attributeSuggestions = [], limits = {} }) {
    const uid = card._key;
    const savedProduct = card.saved === 'product';
    // Saved expense lines can be converted to either type; brand-new cards follow the phase gates.
    const isConversion = card.saved === 'expense';
    const typeAllowed = {
        simple: isConversion || NEW_SIMPLE_PRODUCT_CARDS_ENABLED,
        variable: isConversion || NEW_VARIABLE_PRODUCT_CARDS_ENABLED,
        existing: !isConversion, // Phase 6a: only brand-new cards can pick an existing product
    };
    const canConvert = typeAllowed.simple || typeAllowed.variable || typeAllowed.existing;
    const simple = card.addToProduct && card.productType === 'simple';
    const variable = card.addToProduct && card.productType === 'variable';
    const existing = card.addToProduct && card.productType === 'existing';
    const existingVariable = isExistingVariable(card);

    // Phase 6c: while a NEW product card has a name, look for this store's products with the same
    // name (trimmed, case-insensitive - the server's duplicate rule) and offer to use one instead.
    // The result is kept on the card (_dupFor / _dupMatches, never sent) for the name it was fetched for.
    const url = useStorePath();
    const creatingProduct = (simple || variable) && !savedProduct;
    const currentNameKey = nameKey(card.name);
    useEffect(() => {
        if (!creatingProduct || !currentNameKey || card._dupFor === currentNameKey) return undefined;
        let cancelled = false;
        const t = setTimeout(async () => {
            try {
                const res = await fetch(url(`/purchases/product-name-match?name=${encodeURIComponent(card.name.trim())}`), {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok || cancelled) return;
                const json = await res.json();
                if (!cancelled) onChange({ _dupFor: currentNameKey, _dupMatches: json.products || [] });
            } catch {
                // The server still rejects a duplicate name on save; the shortcut is only a convenience.
            }
        }, 350);
        return () => { cancelled = true; clearTimeout(t); };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [creatingProduct, currentNameKey]);
    const duplicates = creatingProduct && currentNameKey && card._dupFor === currentNameKey ? card._dupMatches || [] : [];
    const confirmedSeparate = creatingProduct && duplicateConfirmed(card);

    const categoryOptions = categories.map((c) => ({ value: c.id, label: c.name }));
    const selectedCategory = categoryOptions.find((o) => String(o.value) === String(card.category_id)) || null;

    const toggleProduct = (checked) => {
        if (!checked && card.original) {
            // Unticking a saved expense line restores its original values exactly.
            onChange({ addToProduct: false, ...card.original });
            return;
        }
        const patch = { addToProduct: checked };
        if (checked && !typeAllowed[card.productType]) {
            patch.productType = typeAllowed.simple ? 'simple' : 'variable';
        }
        if (checked && (patch.productType || card.productType) === 'variable' && !card.apply?.cost) {
            patch.apply = { ...card.apply, cost: card.cost ?? '' };
        }
        onChange(patch);
    };

    const setType = (t) => {
        const patch = { productType: t };
        if (t === 'variable' && !card.apply?.cost) patch.apply = { ...card.apply, cost: card.cost ?? '' };
        if ((t === 'existing') !== (card.productType === 'existing')) {
            // "Selling price" means different things for a new vs an existing product: never carry it over.
            patch.selling_price = '';
            if (card.productType === 'existing' && card.existing && card.name === card.existing.name) patch.name = '';
        }
        onChange(patch);
    };

    const totals = cardTotals(card);

    return (
        <div className={`rounded-2xl border bg-white shadow-card ${savedProduct ? 'border-blue-200' : card.addToProduct ? 'border-primary-200' : 'border-gray-200/70'}`}>
            {/* Card header */}
            <div className="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 sm:px-5">
                <div className="flex min-w-0 items-center gap-2">
                    {savedProduct || card.addToProduct ? <Package className="h-4 w-4 shrink-0 text-primary-500" /> : <Receipt className="h-4 w-4 shrink-0 text-gray-400" />}
                    <span className="text-sm font-semibold text-gray-800">Item {index + 1}</span>
                    <TypeBadge card={card} />
                </div>
                <button
                    type="button"
                    onClick={savedProduct ? undefined : onRemove}
                    disabled={savedProduct}
                    title={savedProduct ? 'Removing product items is temporarily unavailable' : 'Remove item'}
                    className={`rounded p-1.5 ${savedProduct ? 'cursor-not-allowed text-gray-300' : 'text-gray-400 hover:bg-red-50 hover:text-red-600'}`}
                >
                    <Trash2 className="h-4 w-4" />
                </button>
            </div>

            <div className="space-y-4 p-4 sm:p-5">
                {errors.id && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{errors.id}</p>}
                {errors.mode && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{errors.mode}</p>}

                {savedProduct ? (
                    <SavedProductBody card={card} onChange={onChange} errors={errors} />
                ) : (
                    <>
                        {/* Add this to a Product? */}
                        <div className="space-y-3 pb-4 border-b border-gray-100">
                            <div className="flex items-center gap-2">
                                <input
                                    id={`add-to-product-${uid}`}
                                    type="checkbox"
                                    checked={card.addToProduct}
                                    disabled={!canConvert}
                                    onChange={(e) => toggleProduct(e.target.checked)}
                                    className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500 disabled:opacity-50"
                                />
                                <label htmlFor={`add-to-product-${uid}`} className={`text-sm font-medium ${canConvert ? 'text-gray-700 cursor-pointer' : 'text-gray-400'}`}>
                                    Add this to a Product?
                                </label>
                            </div>
                            {!canConvert && (
                                <p className="flex items-start gap-1.5 text-xs text-gray-500">
                                    <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                    Creating a product from a new item is not available.
                                </p>
                            )}

                            {card.addToProduct && (
                                <div>
                                    <Label>Product Type</Label>
                                    <div className="flex flex-wrap gap-x-6 gap-y-2">
                                        {['simple', 'variable', 'existing'].filter((t) => t !== 'existing' || typeAllowed.existing).map((t) => (
                                            <label
                                                key={t}
                                                className={`flex items-center gap-2 ${typeAllowed[t] ? 'cursor-pointer' : 'cursor-not-allowed'}`}
                                                title={typeAllowed[t] ? undefined : 'Coming soon for new items'}
                                            >
                                                <input
                                                    type="radio"
                                                    name={`product_type_${uid}`}
                                                    value={t}
                                                    checked={card.productType === t}
                                                    disabled={!typeAllowed[t]}
                                                    onChange={() => setType(t)}
                                                    className="h-4 w-4 text-primary-600 border-gray-300 focus:ring-primary-500 disabled:opacity-50"
                                                />
                                                <span className={`text-sm font-medium ${typeAllowed[t] ? 'text-gray-700' : 'text-gray-400'}`}>{TYPE_LABELS[t]}</span>
                                            </label>
                                        ))}
                                    </div>
                                    {!typeAllowed.variable && (
                                        <p className="mt-1.5 flex items-start gap-1.5 text-xs text-gray-500">
                                            <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                            Variable products from a new item are coming soon. For now, save it as an expense item and convert it when editing the purchase.
                                        </p>
                                    )}
                                </div>
                            )}

                            {card.addToProduct && card.original && (
                                <p className="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-inset ring-amber-200">
                                    Original expense line: <strong>{card.original.name}</strong> · {card.original.qty != null ? `${card.original.qty} × ${inr(card.original.cost)}` : inr(card.original.cost)} · GST {Number(card.original.gst_percent)}%.
                                    {' '}Untick the box to keep it as an expense. Saving creates a new product and adds its stock.
                                </p>
                            )}
                        </div>

                        {existing ? (
                            <ExistingProductFields card={card} onChange={onChange} errors={errors} limits={limits} />
                        ) : (
                            <div>
                                <Label required>Product / Item Name</Label>
                                <TextInput
                                    value={card.name}
                                    onChange={(e) => onChange({ name: e.target.value })}
                                    placeholder="e.g. Cotton fabric, Boxes, Stationery"
                                    error={errors.name}
                                />
                                {(duplicates.length > 0 || (creatingProduct && (errors.name || '').startsWith('Duplicate product name in this bill'))) && (
                                    duplicates.length > 0 || confirmedSeparate ? (
                                        <DuplicateNameNotice
                                            matches={duplicates}
                                            canSwitch={typeAllowed.existing}
                                            confirmed={confirmedSeparate}
                                            onUse={(product) => onChange(switchToExisting(card, product))}
                                            onSeparate={() => onChange({ allowDuplicateFor: nameKey(card.name) })}
                                            onUndo={() => onChange({ allowDuplicateFor: '' })}
                                        />
                                    ) : (
                                        // Same name as another NEW card on this bill (no existing product to switch to)
                                        <button
                                            type="button"
                                            onClick={() => onChange({ allowDuplicateFor: nameKey(card.name) })}
                                            className="mt-1.5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100"
                                        >
                                            Create as a Separate Product
                                        </button>
                                    )
                                )}
                            </div>
                        )}

                        {card.addToProduct && !existing && (
                            <div className={variable ? 'grid grid-cols-1 gap-4 sm:grid-cols-3' : ''}>
                                <div className={variable ? 'sm:col-span-2' : ''}>
                                    <Label>Category</Label>
                                    <SearchableSelect
                                        options={categoryOptions}
                                        value={selectedCategory}
                                        onChange={(option) => onChange({ category_id: option ? option.value : '' })}
                                        placeholder="Select category..."
                                        isClearable
                                        error={errors.category_id}
                                    />
                                </div>
                                {variable && <GstSelect value={card.gst_percent} onChange={(v) => onChange({ gst_percent: v })} error={errors.gst_percent} />}
                            </div>
                        )}

                        {!variable && !existingVariable && (
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    {/* Expense line: Qty optional - left empty it is saved empty and the cost is the line amount.
                                        Product line: a valid Qty is required - checked here (required, 1 to QTY_MAX, whole number) and on the server. */}
                                    {isExpenseCard(card)
                                        ? <Label>Qty <span className="font-normal text-gray-400">optional</span></Label>
                                        : <Label required>Qty</Label>}
                                    <TextInput type="number" min="1" max={QTY_MAX} required={!isExpenseCard(card)} value={card.qty ?? ''} onChange={(e) => onChange({ qty: e.target.value })} error={errors.qty} />
                                </div>
                                <div>
                                    <Label required>Cost / unit (₹)</Label>
                                    <TextInput type="number" min="0" max={simple || (existing && card.update_cost_price) ? limits.product_cost_max : undefined} step="0.01" value={card.cost ?? ''} onChange={(e) => onChange({ cost: e.target.value })} error={errors.cost} />
                                </div>
                                <GstSelect value={card.gst_percent} onChange={(v) => onChange({ gst_percent: v })} error={errors.gst_percent} />
                            </div>
                        )}

                        {simple && (
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    <Label>SKU</Label>
                                    <TextInput value={card.sku} onChange={(e) => onChange({ sku: e.target.value })} placeholder="e.g. TSHIRT-001" error={errors.sku} />
                                </div>
                                <div>
                                    <Label>Barcode</Label>
                                    <TextInput value={card.barcode} onChange={(e) => onChange({ barcode: e.target.value })} placeholder="EAN / UPC / Code128" error={errors.barcode} />
                                </div>
                                <div>
                                    <Label required>Selling Price (₹)</Label>
                                    <TextInput type="number" min="0" max={limits.selling_price_max} step="0.01" value={card.selling_price} onChange={(e) => onChange({ selling_price: e.target.value })} placeholder="0.00" error={errors.selling_price} />
                                </div>
                            </div>
                        )}

                        {simple && <p className="text-[11px] text-gray-500">The cost per unit becomes the product's cost price, and the GST becomes its tax rate. SKU is generated automatically if left empty.</p>}

                        {existing && !existingVariable && <ExistingProductPriceFields card={card} onChange={onChange} errors={errors} limits={limits} />}

                        {variable && (
                            <VariableProductFields
                                card={card}
                                uid={uid}
                                onChange={onChange}
                                errors={errors}
                                attributeSuggestions={attributeSuggestions}
                                limits={limits}
                            />
                        )}
                    </>
                )}

                <TotalsBox
                    totals={totals}
                    label={!savedProduct && !variable && !existingVariable && cardQty(card) !== null ? `${cardQty(card)} × ${inr(card.cost)}` : null}
                />
            </div>
        </div>
    );
}
