import { useMemo, useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2, Percent, IndianRupee, Gift, ShoppingBag, AlertCircle } from 'lucide-react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath, useCan } from '@/lib/storePath';
import Card, { CardHeader } from '@/Components/Card';
import Button from '@/Components/Button';
import Label from '@/Components/Label';
import TextInput from '@/Components/TextInput';
import SearchableSelect from '@/Components/SearchableSelect';
import {
    OFFER_TYPES, SCOPE_OPTIONS, BUY_SCOPE_OPTIONS, GET_SCOPE_OPTIONS, TIERS_MAX,
    isTiered, newTier, initialOfferForm, offerPayload, productOption, itemPrice, formatRupees,
    isQuantityEligible, newQuantityTier,
} from '@/lib/offers';

// P5 Quantity Tiers: a percentage / fixed-amount offer on chosen products or categories can discount by quantity
const DISCOUNT_MODES = [
    { value: 'same', label: 'Same discount for any quantity' },
    { value: 'quantity', label: 'Discount by quantity' },
];

// Offers Phase 1: create / edit an offer. The fields follow the chosen type; the server (OfferService) validates
// everything again and keeps only the chosen type's settings. Offers Phase 3: orders already saved with an offer keep the
// terms they were saved with when it is edited here.

const TYPE_ICONS = { percent_off: Percent, amount_off: IndianRupee, buy_x_get_y: ShoppingBag, order_reward: Gift };

function ToggleSwitch({ checked, onChange, id }) {
    return (
        <button
            type="button"
            id={id}
            role="switch"
            aria-checked={checked}
            onClick={onChange}
            className={`relative inline-flex h-6 w-11 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 ${checked ? 'bg-primary-500' : 'bg-gray-200'}`}
        >
            <span className={`pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ${checked ? 'translate-x-5' : 'translate-x-0'}`} />
        </button>
    );
}

function FieldError({ message }) {
    return message ? <p className="mt-1 text-sm text-danger-500">{message}</p> : null;
}

/** A row of choice buttons (one selected). */
function Choice({ options, value, onChange, name }) {
    return (
        <div role="radiogroup" aria-label={name} className="flex flex-wrap gap-2">
            {options.map((o) => (
                <button
                    key={o.value}
                    type="button"
                    role="radio"
                    aria-checked={value === o.value}
                    onClick={() => onChange(o.value)}
                    className={`px-3 py-2 rounded-lg border text-sm font-medium transition ${value === o.value
                        ? 'border-primary-500 bg-primary-50 text-primary-700'
                        : 'border-gray-300 text-gray-600 hover:bg-gray-50'}`}
                >
                    {o.label}
                </button>
            ))}
        </div>
    );
}

/** The products or categories a scope needs (nothing for the whole order / any product / the same items). */
function Selection({ scope, productIds, categoryIds, onProducts, onCategories, productOptions, categoryOptions, errors, prefix = '' }) {
    if (scope === 'products') {
        return (
            <div>
                <Label required>Products</Label>
                <SearchableSelect
                    isMulti
                    options={productOptions}
                    value={productOptions.filter((o) => productIds.includes(o.value))}
                    onChange={(selected) => onProducts((selected || []).map((o) => o.value))}
                    placeholder="Search and choose products..."
                    error={errors[`${prefix}product_ids`]}
                />
            </div>
        );
    }
    if (scope === 'categories') {
        return (
            <div>
                <Label required>Categories</Label>
                <SearchableSelect
                    isMulti
                    options={categoryOptions}
                    value={categoryOptions.filter((o) => categoryIds.includes(o.value))}
                    onChange={(selected) => onCategories((selected || []).map((o) => o.value))}
                    placeholder="Search and choose categories..."
                    error={errors[`${prefix}category_ids`]}
                />
            </div>
        );
    }
    return null;
}

function MoneyInput({ value, onChange, error, placeholder, min = '0', ...props }) {
    return <TextInput type="number" min={min} step="0.01" value={value} onChange={(e) => onChange(e.target.value)} placeholder={placeholder} error={error} {...props} />;
}

export default function Form({ offer = null, products = [], categories = [] }) {
    const url = useStorePath();
    const can = useCan();
    const isEditing = !!offer;

    const { data, setData, post, put, transform, processing, errors, clearErrors } = useForm(initialOfferForm(offer));
    // Buy X Get Y: the items the customer gets are free (100 %) or at a % off
    const [getMode, setGetMode] = useState(() => (offer?.get_discount_percent != null && Number(offer.get_discount_percent) < 100 ? 'percent' : 'free'));

    const productById = useMemo(() => Object.fromEntries(products.map((p) => [p.id, p])), [products]);
    const productOptions = useMemo(() => products.map(productOption), [products]);
    const categoryOptions = useMemo(() => categories.map((c) => ({ value: c.id, label: c.name })), [categories]);
    // A reward must be an Active product; one already chosen on this offer stays selectable
    const rewardOptions = products
        .filter((p) => (!p.archived && p.status === 'active') || data.tiers.some((t) => t.reward_product_id === p.id))
        .map(productOption);

    const tiered = isTiered(data.type, data.applies_to);
    const errorCount = Object.keys(errors).length;

    const set = (field) => (value) => setData(field, value);
    const setType = (type) => setData((d) => ({
        ...d,
        type,
        applies_to: type === 'order_reward' ? 'order' : d.applies_to,
        tiers: d.tiers.length ? d.tiers : [newTier()],
    }));
    const updateTier = (key, patch) => setData((d) => ({ ...d, tiers: d.tiers.map((t) => (t.key === key ? { ...t, ...patch } : t)) }));
    const addTier = () => setData((d) => ({ ...d, tiers: [...d.tiers, newTier()] }));
    const removeTier = (key) => {
        setData((d) => ({ ...d, tiers: d.tiers.filter((t) => t.key !== key) }));
        clearErrors(); // tier errors are numbered by position - they would point at the wrong rows now
    };
    // P5 Quantity Tiers: the quantity rows (errors are numbered by position, like the order-value tiers)
    const quantityMode = isQuantityEligible(data.type, data.applies_to) && data.quantity_tiers;
    const updateQtyTier = (key, patch) => setData((d) => ({ ...d, qty_tiers: d.qty_tiers.map((t) => (t.key === key ? { ...t, ...patch } : t)) }));
    const addQtyTier = () => setData((d) => ({ ...d, qty_tiers: [...d.qty_tiers, newQuantityTier()] }));
    const removeQtyTier = (key) => {
        setData((d) => ({ ...d, qty_tiers: d.qty_tiers.filter((t) => t.key !== key) }));
        clearErrors();
    };
    const chooseGetMode = (mode) => {
        setGetMode(mode);
        setData('get_discount_percent', mode === 'free' ? '100' : '');
    };

    function handleSubmit(e) {
        e.preventDefault();
        transform((formData) => offerPayload(formData));
        const options = { preserveScroll: true, onError: () => window.scrollTo({ top: 0, behavior: 'smooth' }) };
        if (isEditing) {
            put(url(`/offers/${offer.id}`), options);
        } else {
            post(url('/offers'), options);
        }
    }

    const cancelHref = can('offers.read') ? url('/offers') : (isEditing ? url(`/offers/${offer.id}/edit`) : url('/offers/create'));
    const selectionProps = {
        productOptions, categoryOptions, errors,
    };

    /** P5 Quantity Tiers: the "Discount by quantity" choice and its rows ("From [qty] items -> [x] % / ₹ off each item"). */
    function renderDiscountMode() {
        if (!isQuantityEligible(data.type, data.applies_to)) return null;
        return (
            <div>
                <Label>Discount</Label>
                <Choice name="Discount" options={DISCOUNT_MODES} value={data.quantity_tiers ? 'quantity' : 'same'}
                    onChange={(v) => { setData('quantity_tiers', v === 'quantity'); clearErrors(); }} />
                <FieldError message={errors.quantity_tiers} />
            </div>
        );
    }

    function renderQuantityTiers(kind) {
        return (
            <div className="space-y-3" data-quantity-tiers>
                <div>
                    <Label required>Quantity tiers</Label>
                    <p className="text-xs text-gray-500">
                        The highest tier reached applies to every item of the offer on the order. Below the first tier there is no discount.
                    </p>
                </div>
                {data.qty_tiers.map((tier, i) => {
                    const e = (field) => errors[`tiers.${i}.${field}`];
                    return (
                        <div key={tier.key} data-qty-tier className="flex flex-wrap items-start gap-3 rounded-lg border border-gray-200 p-3">
                            <div className="w-40">
                                <Label required>From (items)</Label>
                                <TextInput type="number" min="2" step="1" value={tier.min_qty} onChange={(ev) => updateQtyTier(tier.key, { min_qty: ev.target.value })}
                                    placeholder="e.g. 3" error={e('min_qty')} />
                            </div>
                            <div className="w-48">
                                {kind === 'percent' ? (
                                    <>
                                        <Label required>Discount (%)</Label>
                                        <TextInput type="number" min="0" max="100" step="0.01" value={tier.discount_value}
                                            onChange={(ev) => updateQtyTier(tier.key, { discount_value: ev.target.value })} placeholder="e.g. 10" error={e('discount_value')} />
                                    </>
                                ) : (
                                    <>
                                        <Label required>₹ off each item</Label>
                                        <MoneyInput value={tier.discount_value} onChange={(v) => updateQtyTier(tier.key, { discount_value: v })} placeholder="e.g. 50" error={e('discount_value')} />
                                    </>
                                )}
                            </div>
                            {data.qty_tiers.length > 1 && (
                                <button type="button" onClick={() => removeQtyTier(tier.key)} className="mt-7 inline-flex items-center gap-1 text-xs text-red-500 hover:text-red-600">
                                    <Trash2 className="h-3.5 w-3.5" /> Remove
                                </button>
                            )}
                        </div>
                    );
                })}
                <FieldError message={errors.tiers} />
                {data.qty_tiers.length < TIERS_MAX && (
                    <Button type="button" variant="outline" size="sm" onClick={addQtyTier}><Plus className="h-4 w-4" /> Add tier</Button>
                )}
            </div>
        );
    }

    function renderTiers(mode) {
        return (
            <div className="space-y-3">
                <div>
                    <Label required>Order value tiers</Label>
                    <p className="text-xs text-gray-500">Only the highest tier an order reaches applies.</p>
                </div>
                {data.tiers.map((tier, i) => {
                    const product = productById[tier.reward_product_id];
                    const price = itemPrice(product, tier.reward_variant_id);
                    const selectedReward = rewardOptions.find((o) => o.value === tier.reward_product_id) ?? null;
                    const variantOptions = product?.type === 'variable'
                        ? (product.variants ?? []).map((v) => ({ value: v.id, label: `${v.label || 'Variant'}${v.sku ? ` (${v.sku})` : ''} · ${formatRupees(v.price)}` }))
                        : [];
                    const e = (field) => errors[`tiers.${i}.${field}`];

                    return (
                        <div key={tier.key} data-tier className="rounded-xl border border-gray-200 p-4">
                            <div className="mb-3 flex items-center justify-between">
                                <p className="text-sm font-medium text-gray-800">Tier {i + 1}</p>
                                {data.tiers.length > 1 && (
                                    <button type="button" onClick={() => removeTier(tier.key)} className="inline-flex items-center gap-1 text-xs text-red-500 hover:text-red-600">
                                        <Trash2 className="h-3.5 w-3.5" /> Remove
                                    </button>
                                )}
                            </div>
                            {mode === 'amount' ? (
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div>
                                        <Label required>Order value of at least (₹)</Label>
                                        <MoneyInput value={tier.min_order_value} onChange={(v) => updateTier(tier.key, { min_order_value: v })} placeholder="e.g. 3999" error={e('min_order_value')} />
                                    </div>
                                    <div>
                                        <Label required>Discount (₹ off the order)</Label>
                                        <MoneyInput value={tier.discount_value} onChange={(v) => updateTier(tier.key, { discount_value: v })} placeholder="e.g. 500" error={e('discount_value')} />
                                    </div>
                                </div>
                            ) : (
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div>
                                        <Label required>Order value of at least (₹)</Label>
                                        <MoneyInput value={tier.min_order_value} onChange={(v) => updateTier(tier.key, { min_order_value: v })} placeholder="e.g. 4999" error={e('min_order_value')} />
                                    </div>
                                    <div>
                                        <Label required>Product</Label>
                                        <SearchableSelect
                                            options={rewardOptions}
                                            value={selectedReward}
                                            onChange={(opt) => updateTier(tier.key, { reward_product_id: opt ? opt.value : null, reward_variant_id: null })}
                                            placeholder="Choose the product..."
                                            error={e('reward_product_id')}
                                        />
                                    </div>
                                    {product?.type === 'variable' && (
                                        <div>
                                            <Label required>Variant</Label>
                                            <SearchableSelect
                                                options={variantOptions}
                                                value={variantOptions.find((o) => o.value === tier.reward_variant_id) ?? null}
                                                onChange={(opt) => updateTier(tier.key, { reward_variant_id: opt ? opt.value : null })}
                                                placeholder="Choose the variant..."
                                                error={e('reward_variant_id')}
                                            />
                                        </div>
                                    )}
                                    {product?.type !== 'variable' && <FieldError message={e('reward_variant_id')} />}
                                    <div>
                                        <Label required>Special price (₹)</Label>
                                        <MoneyInput value={tier.reward_price} onChange={(v) => updateTier(tier.key, { reward_price: v })} placeholder="0 = free" error={e('reward_price')} />
                                        <p className="mt-1 text-xs text-gray-400">
                                            {price !== null && price !== undefined ? `Regular price ${formatRupees(price)} · ` : ''}Enter 0 to give it free
                                        </p>
                                    </div>
                                    <div>
                                        <Label required>Quantity</Label>
                                        <TextInput type="number" min="1" step="1" value={tier.reward_qty} onChange={(ev) => updateTier(tier.key, { reward_qty: ev.target.value })} error={e('reward_qty')} />
                                    </div>
                                </div>
                            )}
                        </div>
                    );
                })}
                <FieldError message={errors.tiers} />
                {data.tiers.length < TIERS_MAX && (
                    <Button type="button" variant="outline" size="sm" onClick={addTier}><Plus className="h-4 w-4" /> Add tier</Button>
                )}
            </div>
        );
    }

    return (
        <VendorLayout title={isEditing ? 'Edit Offer' : 'Create Offer'}>
            <Head title={isEditing ? 'Edit Offer' : 'Create Offer'} />

            <form onSubmit={handleSubmit} className="space-y-6 max-w-3xl" noValidate>
                {errorCount > 0 && (
                    <div data-offer-errors role="alert" className="flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                        <AlertCircle className="h-4 w-4 mt-0.5 flex-shrink-0" />
                        <p>The offer was not saved. Please correct the highlighted field{errorCount === 1 ? '' : 's'}.</p>
                    </div>
                )}

                {/* Details */}
                <Card>
                    <CardHeader title="Offer Details" />
                    <div className="grid grid-cols-1 gap-5">
                        <div>
                            <Label required>Offer Name</Label>
                            <TextInput value={data.name} onChange={(e) => setData('name', e.target.value)} placeholder="e.g. Diwali Sale" maxLength={255} error={errors.name} />
                        </div>
                        <div>
                            <Label>Description</Label>
                            <textarea
                                value={data.description}
                                onChange={(e) => setData('description', e.target.value)}
                                rows={2}
                                maxLength={500}
                                placeholder="Optional note for your team, e.g. what the offer is for"
                                className={`w-full rounded-xl border bg-white px-3.5 py-2.5 text-sm text-gray-900 placeholder-gray-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 outline-none transition ${errors.description ? 'border-danger-500' : 'border-gray-300 hover:border-gray-400'}`}
                            />
                            <FieldError message={errors.description} />
                        </div>
                    </div>
                </Card>

                {/* Type */}
                <Card>
                    <CardHeader title="Offer Type" />
                    <div role="radiogroup" aria-label="Offer type" className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        {OFFER_TYPES.map((t) => {
                            const Icon = TYPE_ICONS[t.value];
                            const selected = data.type === t.value;
                            return (
                                <button
                                    key={t.value}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected}
                                    onClick={() => setType(t.value)}
                                    className={`flex items-start gap-3 rounded-xl border p-4 text-left transition ${selected ? 'border-primary-500 bg-primary-50 ring-1 ring-primary-500' : 'border-gray-200 hover:bg-gray-50'}`}
                                >
                                    <Icon className={`h-5 w-5 mt-0.5 flex-shrink-0 ${selected ? 'text-primary-600' : 'text-gray-400'}`} />
                                    <span>
                                        <span className="block text-sm font-medium text-gray-900">{t.label}</span>
                                        <span className="block text-xs text-gray-500 mt-0.5">{t.example}</span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                    <FieldError message={errors.type} />
                </Card>

                {/* Percentage discount */}
                {data.type === 'percent_off' && (
                    <Card>
                        <CardHeader title="Percentage Discount" />
                        <div className="space-y-5">
                            <div>
                                <Label required>Applies to</Label>
                                <Choice name="Applies to" options={SCOPE_OPTIONS} value={data.applies_to} onChange={set('applies_to')} />
                                <FieldError message={errors.applies_to} />
                            </div>
                            <Selection scope={data.applies_to} productIds={data.product_ids} categoryIds={data.category_ids}
                                onProducts={set('product_ids')} onCategories={set('category_ids')} {...selectionProps} />
                            {renderDiscountMode()}
                            {quantityMode && renderQuantityTiers('percent')}
                            <div className={`grid grid-cols-1 gap-5 ${quantityMode ? 'sm:grid-cols-2' : 'sm:grid-cols-3'}`}>
                                {!quantityMode && (
                                    <div>
                                        <Label required>Discount (%)</Label>
                                        <TextInput type="number" min="0" max="100" step="0.01" value={data.discount_value} onChange={(e) => setData('discount_value', e.target.value)} placeholder="e.g. 20" error={errors.discount_value} />
                                    </div>
                                )}
                                <div>
                                    <Label>Maximum discount (₹)</Label>
                                    <MoneyInput value={data.max_discount} onChange={set('max_discount')} placeholder="No limit" error={errors.max_discount} />
                                </div>
                                <div>
                                    <Label>Minimum order value (₹)</Label>
                                    <MoneyInput value={data.min_order_value} onChange={set('min_order_value')} placeholder="None" error={errors.min_order_value} />
                                </div>
                            </div>
                        </div>
                    </Card>
                )}

                {/* Fixed amount */}
                {data.type === 'amount_off' && (
                    <Card>
                        <CardHeader title="Fixed Amount Off" />
                        <div className="space-y-5">
                            <div>
                                <Label required>Applies to</Label>
                                <Choice name="Applies to" options={SCOPE_OPTIONS} value={data.applies_to} onChange={set('applies_to')} />
                                <p className="mt-1 text-xs text-gray-500">
                                    {tiered ? 'An amount off the whole order, by order value.' : 'An amount off each unit of the chosen items.'}
                                </p>
                                <FieldError message={errors.applies_to} />
                            </div>
                            {tiered ? renderTiers('amount') : (
                                <>
                                    <Selection scope={data.applies_to} productIds={data.product_ids} categoryIds={data.category_ids}
                                        onProducts={set('product_ids')} onCategories={set('category_ids')} {...selectionProps} />
                                    {renderDiscountMode()}
                                    {quantityMode && renderQuantityTiers('amount')}
                                    <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
                                        {!quantityMode && (
                                            <div>
                                                <Label required>Discount (₹ off each unit)</Label>
                                                <MoneyInput value={data.discount_value} onChange={set('discount_value')} placeholder="e.g. 50" error={errors.discount_value} />
                                            </div>
                                        )}
                                        <div>
                                            <Label>Minimum order value (₹)</Label>
                                            <MoneyInput value={data.min_order_value} onChange={set('min_order_value')} placeholder="None" error={errors.min_order_value} />
                                        </div>
                                    </div>
                                </>
                            )}
                        </div>
                    </Card>
                )}

                {/* Buy X Get Y */}
                {data.type === 'buy_x_get_y' && (
                    <Card>
                        <CardHeader title="Buy X Get Y" />
                        <div className="space-y-6">
                            <div className="space-y-4">
                                <p className="text-sm font-semibold text-gray-800">Customer buys</p>
                                <div className="grid grid-cols-1 gap-5 sm:grid-cols-3">
                                    <div>
                                        <Label required>Quantity</Label>
                                        <TextInput type="number" min="1" step="1" value={data.buy_qty} onChange={(e) => setData('buy_qty', e.target.value)} error={errors.buy_qty} />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <Label required>Of</Label>
                                        <Choice name="Customer buys" options={BUY_SCOPE_OPTIONS} value={data.applies_to} onChange={set('applies_to')} />
                                        <FieldError message={errors.applies_to} />
                                    </div>
                                </div>
                                <Selection scope={data.applies_to} productIds={data.product_ids} categoryIds={data.category_ids}
                                    onProducts={set('product_ids')} onCategories={set('category_ids')} {...selectionProps} />
                            </div>
                            <div className="space-y-4 border-t border-gray-100 pt-5">
                                <p className="text-sm font-semibold text-gray-800">Customer gets</p>
                                <div className="grid grid-cols-1 gap-5 sm:grid-cols-3">
                                    <div>
                                        <Label required>Quantity</Label>
                                        <TextInput type="number" min="1" step="1" value={data.get_qty} onChange={(e) => setData('get_qty', e.target.value)} error={errors.get_qty} />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <Label required>Of</Label>
                                        <Choice name="Customer gets" options={GET_SCOPE_OPTIONS} value={data.get_applies_to} onChange={set('get_applies_to')} />
                                        <FieldError message={errors.get_applies_to} />
                                    </div>
                                </div>
                                <Selection scope={data.get_applies_to} productIds={data.get_product_ids} categoryIds={data.get_category_ids}
                                    onProducts={set('get_product_ids')} onCategories={set('get_category_ids')} prefix="get_" {...selectionProps} />
                                <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
                                    <div>
                                        <Label required>At</Label>
                                        <Choice name="Discount on the items the customer gets" options={[{ value: 'free', label: 'Free' }, { value: 'percent', label: 'A % off' }]}
                                            value={getMode} onChange={chooseGetMode} />
                                        {getMode === 'percent' && (
                                            <div className="mt-2">
                                                <TextInput type="number" min="0" max="100" step="0.01" value={data.get_discount_percent}
                                                    onChange={(e) => setData('get_discount_percent', e.target.value)} placeholder="e.g. 50 (%)" aria-label="Discount (%)" />
                                            </div>
                                        )}
                                        <FieldError message={errors.get_discount_percent} />
                                    </div>
                                    <div>
                                        <Label>Times per order</Label>
                                        <TextInput type="number" min="1" step="1" value={data.max_uses_per_order} onChange={(e) => setData('max_uses_per_order', e.target.value)} placeholder="No limit" error={errors.max_uses_per_order} />
                                        <p className="mt-1 text-xs text-gray-400">How many times the offer can repeat in one order</p>
                                    </div>
                                </div>
                            </div>
                            <div className="border-t border-gray-100 pt-5 sm:w-1/2">
                                <Label>Minimum order value (₹)</Label>
                                <MoneyInput value={data.min_order_value} onChange={set('min_order_value')} placeholder="None" error={errors.min_order_value} />
                            </div>
                        </div>
                    </Card>
                )}

                {/* Special price on order value */}
                {data.type === 'order_reward' && (
                    <Card>
                        <CardHeader title="Special Price on Order Value" subtitle="Give a chosen product at a special price (or free) when the order reaches a value." />
                        {renderTiers('reward')}
                    </Card>
                )}

                {/* Schedule */}
                <Card>
                    <CardHeader title="Schedule & Priority" subtitle="Leave the dates empty to run the offer until you switch it off." />
                    <div className="grid grid-cols-1 gap-5 sm:grid-cols-3">
                        <div>
                            <Label>Starts</Label>
                            <TextInput type="datetime-local" value={data.starts_at} onChange={(e) => setData('starts_at', e.target.value)} error={errors.starts_at} />
                        </div>
                        <div>
                            <Label>Ends</Label>
                            <TextInput type="datetime-local" value={data.ends_at} onChange={(e) => setData('ends_at', e.target.value)} error={errors.ends_at} />
                        </div>
                        <div>
                            <Label>Priority</Label>
                            <TextInput type="number" min="0" max="1000" step="1" value={data.priority} onChange={(e) => setData('priority', e.target.value)} error={errors.priority} />
                            <p className="mt-1 text-xs text-gray-400">Higher wins when offers give the same saving</p>
                        </div>
                    </div>
                </Card>

                {/* Active */}
                <Card>
                    <div className="flex items-center justify-between">
                        <div>
                            <p className="text-sm font-medium text-gray-900">Active</p>
                            <p className="text-xs text-gray-500 mt-0.5">Inactive offers are kept but never used</p>
                        </div>
                        <ToggleSwitch id="active-toggle" checked={!!data.active} onChange={() => setData('active', !data.active)} />
                    </div>
                </Card>

                {/* Actions */}
                <div className="flex items-center gap-3">
                    <Button type="submit" loading={processing}>{isEditing ? 'Save Changes' : 'Create Offer'}</Button>
                    <Button type="button" variant="outline" href={cancelHref}>Cancel</Button>
                </div>
            </form>
        </VendorLayout>
    );
}
