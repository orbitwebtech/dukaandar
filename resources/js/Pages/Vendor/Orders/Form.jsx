import { Head, Link, useForm, router, usePage } from '@inertiajs/react';
import { useState, useMemo, useEffect, useRef, useContext } from 'react';
import VendorLayout from '@/Layouts/VendorLayout';
import SkuTag from '@/Components/SkuTag';
import { useStorePath } from '@/lib/storePath';
import Card, { CardHeader } from '@/Components/Card';
import SearchableSelect from '@/Components/SearchableSelect';
import TextInput from '@/Components/TextInput';
import Label from '@/Components/Label';
import Button from '@/Components/Button';
import PhoneInput from '@/Components/PhoneInput';
import { splitPhone, combinePhone, DEFAULT_DIAL } from '@/lib/countryCodes';
import { customerMatches } from '@/lib/customerSearch';
import { rowErrorMessages, customerStepError, unhandledErrorMessages } from '@/lib/orderFormErrors';
import { orderTotals, lineAmount, round2 } from '@/lib/orderTotals';
import { orderDiscountError } from '@/lib/discountLimits';
import { initialCouponDiscount, discountForCouponCode, isCouponDiscountLocked, normalizeCode, activeCouponFor, isOriginalCouponCode, pendingCouponCode, couponSuccessMessage } from '@/lib/couponDiscount';
import { Plus, Trash2, UserPlus, ShoppingCart, X, Camera, Percent } from 'lucide-react';
import BarcodeScannerModal from '@/Components/BarcodeScannerModal';
import Modal from '@/Components/Modal';
import { statusOptions, statusChangeConfirmation } from '@/lib/orderStatus';
import { lineStock, stockHint } from '@/lib/orderStock';
import ProductThumb, { ThumbLabel } from '@/Components/Products/ProductThumb';
import OffersPanel, { OrderOffersContext, useOfferPreview } from '@/Components/Orders/OffersPanel';
import {
    offersLive as offersAreLive, offerPreviewBody, offerTotalsInput, offerRowsInfo, offersPanelModel, offerPayloadFields, submittedItems, submitGate,
    seedFromSavedOrder, rewardRow, scannerTarget, usedVariantIds as usedVariantIdsFor, orderDiscountNote, totalChangedNotice, ownTakenByStockKey, offerIdList,
    shownOfferResult, savedRewardName,
} from '@/lib/orderOffers';
import { dateOnly, localToday } from '@/lib/dates';

// P5: product picker options show the Main Image (display only)
const productOptionLabel = (option) => <ThumbLabel src={option.product?.main_image} label={option.label} />;

const formatCurrency = (amount) =>
    '₹' + Number(amount || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });

let itemKeyCounter = 0;
const makeKey = () => `item_${++itemKeyCounter}_${Date.now()}`;

const emptyItem = () => ({
    _key: makeKey(),
    product_id: null,
    variant_id: null,
    qty: 1,
    unit_price: '',
    line_discount_type: 'flat',
    line_discount_value: 0,
});

function variantLabel(v) {
    if (!v) return '';
    if (!v.attributes) return `Variant ${v.id}`;
    if (typeof v.attributes !== 'object') return String(v.attributes);
    return Object.entries(v.attributes).map(([k, val]) => `${k}: ${val}`).join(' · ');
}

function ItemRow({ item, idx, products, productOptions, allItems, allErrors, updateItem, removeItem, handleProductChange, handleVariantChange, isEdit, order, canRemove, limits = {}, reservedStock = {}, needsStock = true }) {
    const [discountOpen, setDiscountOpen] = useState(
        Number(item.line_discount_value || 0) > 0
    );
    // Offers Phase 3: this row's offer (the OffersPanel.jsx context - the props stay as they are): the discount counted in the
    // totals, the offer's name, the reward offer's name, the offers check's errors for it and the quantity that fixes a reward line
    const offerRows = useContext(OrderOffersContext);
    const rowOffer = offerRows?.rows?.[item._key] ?? null;
    const isReward = !!item.reward;

    const selectedProduct = products.find((p) => p.id === item.product_id);
    const isVariable = selectedProduct?.type === 'variable' && selectedProduct?.variants?.length > 0;
    const selectedVariant = isVariable ? selectedProduct.variants.find(v => v.id === item.variant_id) : null;

    // Offers Phase 3: only rows with the same reward mark hide each other's variants (a variant can be a reward and a normal line)
    const usedVariantIds = usedVariantIdsFor(allItems, item);
    const variantOptions = isVariable
        ? selectedProduct.variants
            .filter(v => v.id === item.variant_id || !usedVariantIds.includes(v.id))
            .map((v) => ({ value: v.id, label: `${variantLabel(v)}${v.sku ? ` (SKU: ${v.sku})` : ""}` }))
        : [];

    const lineTotal = round2(lineAmount(item)); // N1: rounded like the saved line_total
    // Offers Phase 3: an item offer / special price comes off the line (C4) - the total after it; the one before it struck through
    const offerDiscount = rowOffer?.discount ?? 0;
    const netLineTotal = offerDiscount > 0 ? round2(Math.max(0, lineAmount(item) - offerDiscount)) : lineTotal;

    // M6: stock on hand, the units other Confirmed orders reserve (from the server) and what is available for this order -
    // a hint only: the server checks (and never refuses an edit for quantities it does not add). An edited delivered order
    // gets back what it took (all its lines of this item).
    const ownTaken = isEdit && order.status === 'delivered'
        ? (order.items ?? [])
            .filter((oi) => oi.product_id === item.product_id && (oi.variant_id ?? null) === (item.variant_id ?? null))
            .reduce((sum, oi) => sum + (Number(oi.qty) || 0), 0)
        : 0;
    const stock = lineStock({ product: selectedProduct, variantId: item.variant_id ?? null, reservedStock, ownTaken });
    const hint = stockHint(stock, item.qty, { needsStock });
    const overStock = hint?.tone === 'over';
    const outOfStock = hint?.tone === 'out';

    // H3: the server's errors for this row (stock, quantity, product, price, discount), shown under the row. A variable
    // product's variant picker shows its own error, and an empty row's product picker its own - not repeated here.
    // Offers Phase 3: plus the offers check's errors for this row (a reward line the order doesn't earn, or not all of it), once each
    const rowMessages = [...new Set([...rowErrorMessages(allErrors, idx, !item.product_id ? ['product_id'] : (isVariable ? ['variant_id'] : [])),
        ...(rowOffer?.errors ?? [])])];
    const rowErrorList = (className) => rowMessages.length > 0 && (
        <div data-row-errors className={`space-y-0.5 ${className}`}>
            {rowMessages.map((m) => <p key={m} className="text-xs text-red-600">{m}</p>)}
        </div>
    );

    // Empty / un-picked row → render the full pickers (manual entry mode)
    if (!item.product_id) {
        return (
            <div className="rounded-lg border border-dashed border-gray-300 bg-white p-3 space-y-2">
                <div className="flex items-center justify-between">
                    <span className="text-xs font-semibold text-gray-500">Item {idx + 1}</span>
                    {canRemove && (
                        <button type="button" onClick={() => removeItem(item._key)} className="rounded p-1 text-gray-400 hover:text-red-600 hover:bg-red-50">
                            <Trash2 className="h-3.5 w-3.5" />
                        </button>
                    )}
                </div>
                <SearchableSelect
                    options={productOptions}
                    value={null}
                    onChange={(opt) => handleProductChange(item._key, opt)}
                    placeholder="Search product…"
                    error={allErrors[`items.${idx}.product_id`]}
                    formatOptionLabel={productOptionLabel /* P5: thumbnail; searching still matches the label text */}
                />
                {rowErrorList('')}
            </div>
        );
    }

    return (
        <div className={`rounded-lg border ${overStock || outOfStock || rowMessages.length > 0 ? 'border-red-200 bg-red-50/30' : 'border-gray-200 bg-white'} px-3 py-2`}>
            <div className="flex items-start gap-2">
                {/* Index number */}
                <span className="text-xs font-semibold text-gray-400 mt-2 w-5 text-right shrink-0">{idx + 1}.</span>

                {/* P5: Main Image (display only); placeholder for a product not in the active list (draft / archived) */}
                <ProductThumb src={selectedProduct?.main_image} size={32} className="mt-0.5" />

                {/* Product info */}
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-medium text-gray-900 truncate">{selectedProduct?.name || 'Unknown product'}<SkuTag sku={selectedProduct?.sku} /></p>
                    {isReward && (
                        <span data-reward-badge className="mt-0.5 inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-200">
                            Reward · {rowOffer?.rewardName || item._rewardName || 'offer'}
                        </span>
                    )}
                    {isVariable && (
                        <div className="mt-0.5">
                            {/* Offers Phase 3: a reward row's item is the reward's - shown, not picked */}
                            {!isReward && (variantOptions.length > 1 || !selectedVariant) ? (
                                <select
                                    value={item.variant_id || ''}
                                    onChange={(e) => handleVariantChange(item._key, variantOptions.find(o => String(o.value) === e.target.value), item.product_id)}
                                    className="text-xs rounded border border-gray-200 px-1.5 py-0.5 bg-white"
                                >
                                    <option value="">Pick variant…</option>
                                    {variantOptions.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}
                                </select>
                            ) : (
                                <span className="text-xs text-gray-500">{variantLabel(selectedVariant)}<SkuTag sku={selectedVariant?.sku} /></span>
                            )}
                            {allErrors[`items.${idx}.variant_id`] && (
                                <p className="text-[10px] text-red-600 mt-0.5">{allErrors[`items.${idx}.variant_id`]}</p>
                            )}
                        </div>
                    )}
                    {hint && (
                        <p className={`text-[10px] mt-0.5 ${outOfStock ? 'text-red-600 font-medium' : overStock ? 'text-amber-600 font-medium' : 'text-gray-400'}`}>
                            {hint.text}
                        </p>
                    )}
                    {!isReward && rowOffer?.offerName && (
                        <span data-offer-badge className="mt-0.5 inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-medium text-emerald-700 ring-1 ring-inset ring-emerald-200">
                            {rowOffer.offerName}{offerDiscount > 0 ? ` −${formatCurrency(offerDiscount)}` : ''}
                        </span>
                    )}
                </div>

                {/* Compact qty + price + total */}
                <div className="flex items-center gap-1.5 shrink-0">
                    <div className="flex flex-col items-center">
                        <span className="text-[9px] text-gray-400 uppercase">Qty</span>
                        <input
                            type="number"
                            min="1"
                            max={limits.qty_max /* L3: the server's quantity limit. M6: no stock-based maximum - it blocked saving an
                                order whose product ran out (even as Cancelled); the hint shows the stock and the server checks it */}
                            value={item.qty}
                            onChange={(e) => updateItem(item._key, { qty: e.target.value })}
                            onBlur={(e) => updateItem(item._key, { qty: parseInt(e.target.value) || 1 })}
                            className={`w-14 rounded border px-1.5 py-1 text-sm text-center ${overStock ? 'border-red-300' : 'border-gray-300'} focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none`}
                        />
                    </div>
                    <div className="flex flex-col items-center">
                        <span className="text-[9px] text-gray-400 uppercase">Price</span>
                        <input
                            type="number"
                            min="0"
                            max={limits.unit_price_max /* L3: the server's unit price limit */}
                            step="0.01"
                            value={item.unit_price}
                            onChange={(e) => updateItem(item._key, { unit_price: e.target.value })}
                            className="w-20 rounded border border-gray-300 px-1.5 py-1 text-sm text-right focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none"
                        />
                    </div>
                    <div className="flex flex-col items-end ml-1">
                        <span className="text-[9px] text-gray-400 uppercase">Total</span>
                        {offerDiscount > 0 && (
                            <span data-line-gross className="text-[10px] leading-none text-gray-400 line-through">{formatCurrency(lineTotal)}</span>
                        )}
                        <span className="text-sm font-semibold text-gray-900 px-1 py-1">{formatCurrency(netLineTotal)}</span>
                    </div>
                    {/* Offers Phase 3: a reward line has no line discount (R4) */}
                    {!isReward && (
                        <button
                            type="button"
                            onClick={() => setDiscountOpen(o => !o)}
                            className={`mt-3 rounded p-1 ${discountOpen ? 'text-primary-600 bg-primary-50' : 'text-gray-400 hover:text-gray-700 hover:bg-gray-100'}`}
                            title="Toggle line discount"
                        >
                            <Percent className="h-3.5 w-3.5" />
                        </button>
                    )}
                    {canRemove && (
                        <button
                            type="button"
                            onClick={() => removeItem(item._key)}
                            className="mt-3 rounded p-1 text-gray-400 hover:text-red-600 hover:bg-red-50"
                            title="Remove"
                        >
                            <Trash2 className="h-3.5 w-3.5" />
                        </button>
                    )}
                </div>
            </div>

            {rowErrorList('mt-1 ml-7')}

            {/* Offers Phase 3: one-click fixes for a reward line the order doesn't earn (or not all of it) */}
            {isReward && (rowOffer?.errors?.length > 0 || allErrors[`items.${idx}.reward`]) && (
                <div data-reward-fixes className="mt-1 ml-7 flex flex-wrap gap-2">
                    {rowOffer?.fixQty && (
                        <button type="button" onClick={() => updateItem(item._key, { qty: rowOffer.fixQty })}
                            className="rounded border border-gray-300 bg-white px-2 py-0.5 text-xs font-medium text-gray-700 hover:bg-gray-50">
                            Set quantity to {rowOffer.fixQty}
                        </button>
                    )}
                    <button type="button" onClick={() => updateItem(item._key, { reward: false })}
                        className="rounded border border-gray-300 bg-white px-2 py-0.5 text-xs font-medium text-gray-700 hover:bg-gray-50">
                        Make normal line
                    </button>
                    {canRemove && (
                        <button type="button" onClick={() => removeItem(item._key)}
                            className="rounded border border-red-200 bg-white px-2 py-0.5 text-xs font-medium text-red-600 hover:bg-red-50">
                            Remove
                        </button>
                    )}
                </div>
            )}

            {discountOpen && !isReward && (
                <div className="mt-2 ml-7 flex items-center gap-2 pt-2 border-t border-gray-100">
                    <span className="text-[10px] text-gray-500 uppercase">Line Discount</span>
                    <select
                        value={item.line_discount_type}
                        onChange={(e) => updateItem(item._key, { line_discount_type: e.target.value })}
                        className="rounded border border-gray-300 px-1.5 py-1 text-xs"
                    >
                        <option value="flat">Flat ₹</option>
                        <option value="percent">%</option>
                    </select>
                    <input
                        type="number"
                        min="0"
                        step="0.01"
                        value={item.line_discount_value}
                        onChange={(e) => updateItem(item._key, { line_discount_value: e.target.value })}
                        className="w-20 rounded border border-gray-300 px-1.5 py-1 text-xs text-right"
                        placeholder="0"
                    />
                </div>
            )}
        </div>
    );
}

export default function Form({ customers = [], products = [], nextOrderNumber, settings, order, salesPeople = [], defaultSalesUserId = null, limits = {}, orderVersion = null, allowedStatuses = null, reservedStock = {} }) {
    const url = useStorePath();
    const isEdit = Boolean(order);

    const buildInitialItems = () => {
        if (isEdit && order.items?.length) {
            return order.items.map((item) => {
                // Offers Phase 3: the saved reward offer's name - the row's badge keeps it once an answer no longer names it
                const rewardName = savedRewardName(order, item);
                return {
                    _key: makeKey(),
                    product_id: item.product_id,
                    variant_id: item.variant_id || null,
                    qty: item.qty,
                    unit_price: item.unit_price,
                    line_discount_type: item.line_discount_type || 'flat',
                    line_discount_value: item.line_discount_value || 0,
                    ...(item.is_reward ? { reward: true } : {}), // Offers Phase 3: a line added as an offer's reward stays one
                    ...(rewardName ? { _rewardName: rewardName } : {}),
                };
            });
        }
        return [emptyItem()];
    };
    // Offers Phase 3: built once - an edited order's saved offers are shown on these rows (by key) before its first offers check
    const [initialItems] = useState(buildInitialItems);
    // Orders M11: the shop's day (IST) from the server - the new order's default date
    const businessToday = usePage().props.today;

    const { data, setData, post, put, processing, errors } = useForm({
        customer_id: order?.customer_id || null,
        sales_user_id: order?.sales_user_id ?? defaultSalesUserId ?? '',
        new_customer: { name: '', whatsapp: '' },
        // Orders M11: the saved day exactly as stored (read as text, never moved through a UTC Date); a new order: the shop's day
        order_date: order?.order_date
            ? dateOnly(order.order_date)
            : (dateOnly(businessToday) || localToday()),
        items: initialItems,
        discount_type: order?.discount_type || 'flat',
        discount_value: order?.discount_value || 0,
        shipping_cost: order?.shipping_cost || 0,
        payment_method: order?.payment_method || 'cash',
        payment_status: order?.payment_status || 'paid',
        coupon_code: order?.coupon_code || '',
        notes: order?.notes || '',
        status: order?.status || 'delivered',
        // M3: the version of the order this form was opened with - kept in the form's data (not read from the props at
        // submit), so after a "changed by someone else" refusal the same form keeps being refused until the page is reloaded
        order_version: orderVersion,
    });

    const [showNewCustomer, setShowNewCustomer] = useState(false);
    const [newPhone, setNewPhone] = useState({ dial: DEFAULT_DIAL, national: '' });
    const [customerSearch, setCustomerSearch] = useState('');
    const [submitting, setSubmitting] = useState(false);
    // M5: Update with a changed status first shows what the change will do; nothing is sent before Confirm
    const [statusConfirmOpen, setStatusConfirmOpen] = useState(false);
    const [scanInput, setScanInput] = useState('');
    const [scanFeedback, setScanFeedback] = useState(null);
    const [scanLooking, setScanLooking] = useState(false);
    const [scannerOpen, setScannerOpen] = useState(false);
    const scanInputRef = useRef(null);
    const [couponState, setCouponState] = useState({ status: 'idle', message: '' });
    const [couponChecking, setCouponChecking] = useState(false);
    // N2: the coupon in charge of the order discount - the edited order's own coupon, or the last one "Apply" accepted.
    // While the code field holds it, the discount fields show its discount and are locked (lib/couponDiscount.js).
    const [couponDiscount, setCouponDiscount] = useState(() => initialCouponDiscount(order));
    // N10 (D6): the edited order's OWN coupon on the terms the order saved - the server keeps it on those terms, so its code
    // always brings them back (even after another coupon was applied) and "Apply" is not used for it. None for a new order.
    const [originalCoupon] = useState(() => initialCouponDiscount(order));
    const [removedCouponCode, setRemovedCouponCode] = useState(null); // whose discount the code field last removed (note)
    const activeCoupon = activeCouponFor(data.coupon_code, couponDiscount, originalCoupon);
    const discountLocked = isCouponDiscountLocked(data.coupon_code, couponDiscount, originalCoupon);
    const isOrderOwnCoupon = isOriginalCouponCode(data.coupon_code, originalCoupon);
    const pageErrors = usePage().props.errors || {};
    // L4: a typed code that no coupon is in charge of (never applied) blocks saving until it is applied or cleared
    const couponPending = pendingCouponCode(data.coupon_code, couponDiscount, originalCoupon);
    const [couponPendingBlocked, setCouponPendingBlocked] = useState(false); // a save was refused for it: the note turns red
    const couponInputRef = useRef(null);
    const discountInputRef = useRef(null); // H1: the Order Discount value field - focused when its check stops a save
    const allErrors = { ...pageErrors, ...errors };
    const otherErrors = unhandledErrorMessages(allErrors); // H3: shown near the Create / Update button

    // ---- Offers Phase 3 ----
    // The form checks the offers (the offers preview, App\Services\OrderOfferPricing - the save's own pricing) only while they
    // are live: the store may run some (offersActive), the edited order has saved or removed offers, or a save was refused
    // because the offers changed (Q9). While not live nothing is asked and a save sends exactly what it always sent.
    const { offersActive = false, removedOffers: savedRemovedOffers = [], offersFingerprint = null } = usePage().props;
    const rawPageErrors = usePage().props.errors;
    const [offersForcedLive, setOffersForcedLive] = useState(false);
    const offersLive = offersForcedLive
        || offersAreLive({ offersActive, order: isEdit ? order : null, removedOffers: savedRemovedOffers, offersError: allErrors.offers });
    const [removedOfferIds, setRemovedOfferIds] = useState(() => offerIdList((savedRemovedOffers ?? []).map((r) => r.offer_id)));
    const [removedOfferNames, setRemovedOfferNames] = useState(() => Object.fromEntries((savedRemovedOffers ?? []).map((r) => [r.offer_id, r.name])));
    const [recheckOffers, setRecheckOffers] = useState(false);
    const [offersSeed] = useState(() => (isEdit ? seedFromSavedOrder(order, initialItems) : null)); // the saved offers, before any check
    const offersBody = useMemo(() => offerPreviewBody({
        items: data.items, couponCode: data.coupon_code, discountType: data.discount_type, discountValue: data.discount_value,
        removedOfferIds, recheck: recheckOffers, status: data.status,
    }), [data.items, data.coupon_code, data.discount_type, data.discount_value, removedOfferIds, recheckOffers, data.status]);
    const offerPreview = useOfferPreview({
        live: offersLive,
        url: isEdit ? url('/orders/' + order.id + '/offers-preview') : url('/orders/offers-preview'),
        body: offersBody,
        submitting,
        checkAtStart: isEdit, // an edit's panel fills at once; a new order is checked once its form changes
    });
    // Fresh: the answer about the form as it is counts (it came while the form was as it is, or the form came back to a state
    // checked at most 30 s before - lib/orderOffers.js answerCounts(); older ones are asked about again) - or nothing changed
    // since the page opened and the edit page sent the fingerprint of the saved offers (until a save is refused for its
    // offers). Failed: the check of the form as it is failed.
    const offersStartKey = useRef(offerPreview.bodyKey).current;
    const [offersStartUsable, setOffersStartUsable] = useState(true);
    const offersAnswer = offerPreview.answer;
    const freshOffers = offersAnswer?.ok && offersAnswer.key === offerPreview.bodyKey ? offersAnswer.result : null;
    const offersUnchanged = offersStartUsable && typeof offersFingerprint === 'string' && offerPreview.bodyKey === offersStartKey;
    const offersFresh = !!freshOffers || offersUnchanged;
    const offersFailed = !!offersAnswer && !offersAnswer.ok && offersAnswer.key === offerPreview.bodyKey;
    const offersBlocked = offersFailed && !offersUnchanged;
    const offersFingerprintNow = freshOffers ? freshOffers.fingerprint : (offersUnchanged ? offersFingerprint : null);
    // What the form shows: the good answer about the form as it is, else the newest one (a newer check is on its way), else the
    // edited order's saved offers. While the edit page is as it opened (its save goes at once with the page's fingerprint of the
    // saved offers - the KEPT path), only an answer about the form as it is, else the saved offers: never another state's answer
    const shownOffers = shownOfferResult({
        live: offersLive, shown: offerPreview.shown, bodyKey: offerPreview.bodyKey, unchanged: offersUnchanged, seed: offersSeed,
    });

    // A save refused because the offers changed: offers are live from now on, and checked again at once
    useEffect(() => {
        if (!rawPageErrors?.offers) return;
        setOffersForcedLive(true);
        setOffersStartUsable(false);
        offerPreview.invalidate();
    }, [rawPageErrors]);

    // Reset coupon validation if code or customer changes
    useEffect(() => {
        setCouponState({ status: 'idle', message: '' });
    }, [data.coupon_code, data.customer_id, showNewCustomer]);

    // ---- Customer options ----
    const customerOptions = useMemo(() =>
        customers.map((c) => ({
            value: c.id,
            // C2: an edited order may keep its own customer after that customer was deleted
            label: `${c.name} · ${c.whatsapp}${c.deleted_at ? ' (deleted)' : ''}`,
            customer: c,
        })),
    [customers]);

    // Custom filter: match anywhere in name OR whatsapp (not just label start); H4: a phone number also matches by
    // its digits, so "98765 43210" finds "+919876543210" instead of offering to add the customer again
    const filterCustomers = (option, inputValue) => customerMatches(option.data.customer, inputValue);

    // ---- Product options ----
    const productOptions = useMemo(() =>
        products.map((p) => {
            const totalStock = p.type === 'variable'
                ? (p.variants || []).reduce((s, v) => s + (Number(v.stock_qty) || 0), 0)
                : Number(p.stock_qty) || 0;
            const isOut = totalStock <= 0;
            return {
                value: p.id,
                label: `${p.name}${p.sku ? ` (${p.sku})` : ''}${isOut ? ' — OUT OF STOCK' : ''}`,
                product: p,
                isDisabled: isOut,
            };
        }),
    [products]);

    // ---- Item helpers (using direct value, NOT callback) ----
    const updateItem = (key, patch) => {
        const newItems = data.items.map((item) =>
            item._key === key ? { ...item, ...patch } : item
        );
        setData('items', newItems);
    };

    const addItem = () => {
        setData('items', [...data.items, emptyItem()]);
    };

    // ---- Barcode scan: look up product/variant and add to items (or bump qty) ----
    const handleScannedCode = async (raw) => {
        const code = String(raw || '').trim();
        if (!code) return;
        setScanLooking(true);
        setScanFeedback(null);
        try {
            const res = await fetch(url(`/products/lookup?code=${encodeURIComponent(code)}`), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!res.ok) {
                setScanFeedback({ type: 'error', text: `Lookup HTTP ${res.status}` });
                return;
            }
            const json = await res.json();
            if (!json.found) {
                setScanFeedback({ type: 'error', text: json.message || 'No match' });
                return;
            }

            // Use the FUNCTIONAL form so we always update the latest state, not a stale closure
            // captured when the modal opened.
            setData((prev) => {
                const items = Array.isArray(prev.items) ? prev.items : [];
                // Offers Phase 3: a scan bumps a normal row of the item - never a reward row
                const existing = scannerTarget(items, json.product_id, json.variant_id);
                if (existing) {
                    return {
                        ...prev,
                        items: items.map(it =>
                            it._key === existing._key
                                ? { ...it, qty: (parseInt(it.qty) || 0) + 1 }
                                : it
                        ),
                    };
                }
                const lastEmptyIdx = items.findIndex(it => !it.product_id);
                const newRow = {
                    ...emptyItem(),
                    product_id: json.product_id,
                    variant_id: json.variant_id ?? null,
                    qty: 1,
                    unit_price: json.price ?? 0,
                };
                let nextItems;
                if (lastEmptyIdx >= 0) {
                    nextItems = [...items];
                    nextItems[lastEmptyIdx] = { ...nextItems[lastEmptyIdx], ...newRow, _key: nextItems[lastEmptyIdx]._key };
                } else {
                    nextItems = [...items, newRow];
                }
                return { ...prev, items: nextItems };
            });

            setScanFeedback({ type: 'success', text: 'Product added successfully' });
            offerPreview.checkNow(); // Offers Phase 3: a scan is checked at once (even when it only bumps a quantity)
        } catch (err) {
            console.error('Scan handler error:', err);
            setScanFeedback({ type: 'error', text: 'Lookup failed: ' + (err?.message || 'unknown') });
        } finally {
            setScanLooking(false);
            setScanInput('');
            setTimeout(() => { try { scanInputRef.current?.focus(); } catch {} }, 50);
            setTimeout(() => setScanFeedback(null), 4000);
        }
    };

    const onScanKeyDown = (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            handleScannedCode(scanInput);
        }
    };

    const removeItem = (key) => {
        if (data.items.length <= 1) return;
        setData('items', data.items.filter((i) => i._key !== key));
    };

    const handleProductChange = (key, opt) => {
        if (!opt) {
            updateItem(key, { product_id: null, variant_id: null, unit_price: '', line_discount_type: 'flat', line_discount_value: 0 });
            return;
        }
        const product = opt.product;
        // For simple products, auto-fill selling_price
        const price = product.type === 'simple' ? (product.selling_price || '') : '';
        updateItem(key, { product_id: opt.value, variant_id: null, unit_price: price });
    };

    const handleVariantChange = (key, opt, productId) => {
        if (!opt) {
            updateItem(key, { variant_id: null });
            return;
        }
        const product = products.find((p) => p.id === productId);
        const variant = product?.variants?.find((v) => v.id === opt.value);
        updateItem(key, { variant_id: opt.value, unit_price: variant?.price || '' });
    };

    // ---- Customer quick-add toggle ----
    const startNewCustomer = (inputValue) => {
        setShowNewCustomer(true);
        setData('customer_id', null);
        // If input looks like a phone number, pre-fill whatsapp; otherwise pre-fill name
        const isPhone = /^\+?\d[\d\s-]{5,}$/.test(inputValue?.trim() || '');
        const phone = isPhone ? splitPhone(inputValue) : { dial: DEFAULT_DIAL, national: '' };
        setNewPhone(phone);
        setData('new_customer', {
            name: isPhone ? '' : (inputValue || ''),
            whatsapp: isPhone ? combinePhone(phone.dial, phone.national) : '',
        });
    };

    const handleNewPhoneChange = (nextDial, nextNational) => {
        setNewPhone({ dial: nextDial, national: nextNational });
        setData('new_customer', { ...data.new_customer, whatsapp: combinePhone(nextDial, nextNational) });
    };

    const cancelNewCustomer = () => {
        setShowNewCustomer(false);
        setNewPhone({ dial: DEFAULT_DIAL, national: '' });
        setData('new_customer', { name: '', whatsapp: '' });
    };

    // ---- Totals ----
    // N1: computed exactly as the server will save them (lib/orderTotals.js). When editing, settings.prices_include_tax is
    // the mode the ORDER was saved with (OrderController::edit) and each line already on the order keeps its saved GST
    // rate (M2); a new order uses the store's current setting and each product's current rate.
    const pricesIncludeTax = !!settings?.prices_include_tax;
    const productById = useMemo(() => {
        const m = {};
        for (const p of products) m[p.id] = p;
        return m;
    }, [products]);

    // Offers Phase 3: with the offers shown - item offers and special prices come off their lines, the order-discount offer off
    // the order while there is no coupon / manual discount (D3); null while offers are not live (the totals of before)
    const offersInput = offersLive ? offerTotalsInput(data.items, shownOffers) : null;
    const totals = orderTotals({
        items: data.items,
        productById,
        savedItems: isEdit ? (order.items || []) : [],
        pricesIncludeTax,
        discountType: data.discount_type,
        discountValue: data.discount_value,
        couponCode: data.coupon_code,
        shippingCost: data.shipping_cost,
        offers: offersInput,
    });
    const subtotal = totals.rawSubtotal; // unrounded: the coupon check below sends it, as before (Offers Phase 3: after item offers)

    // ---- Offers Phase 3: the rows' offers, the offers panel and its actions ----
    const offerRowsContext = { rows: offersLive ? offerRowsInfo(data.items, shownOffers, offersInput) : {} };
    const removedOffersShown = removedOfferIds.map((id) => ({
        offer_id: id,
        name: shownOffers?.removed_offers?.find((r) => Number(r.offer_id) === id)?.name ?? removedOfferNames[id] ?? shownOffers?.offer_names?.[id] ?? 'Offer',
    }));
    const offersModel = offersLive ? offersPanelModel({
        result: shownOffers,
        removedOffers: removedOffersShown,
        isEdit,
        recheck: recheckOffers,
        items: data.items,
        productById,
        reservedStock: reservedStock ?? {},
        ownTaken: isEdit ? ownTakenByStockKey(order, productById) : {},
        needsStock: data.status !== 'cancelled',
    }) : null;
    // D3: the note under Order Discount - the order-discount offer in the slot, or the ones a coupon / manual discount keeps out
    const offerDiscountNote = offersLive ? orderDiscountNote({
        result: shownOffers, slotTaken: !!data.coupon_code || (parseFloat(data.discount_value) || 0) > 0, format: formatCurrency,
    }) : null;

    const removeOffer = (offerId, name) => {
        setRemovedOfferNames((names) => ({ ...names, [offerId]: name }));
        setRemovedOfferIds((ids) => offerIdList([...ids, offerId]));
    };
    const restoreOffer = (offerId) => setRemovedOfferIds((ids) => ids.filter((id) => id !== offerId));
    // Add reward: the reward item at its regular price, marked as a reward (the special price comes off as the offer's discount),
    // in the empty row if there is one (like a scan), else a new row - checked at once
    const addRewardRow = (suggestion, offerName) => {
        const row = rewardRow(suggestion, productById);
        if (!row) return;
        const emptyIdx = data.items.findIndex((it) => !it.product_id);
        const newRow = { _key: emptyIdx >= 0 ? data.items[emptyIdx]._key : makeKey(), ...row, _rewardName: offerName };
        setData('items', emptyIdx >= 0 ? data.items.map((it, i) => (i === emptyIdx ? newRow : it)) : [...data.items, newRow]);
        offerPreview.checkNow();
    };
    const retryOffers = () => offerPreview.checkNow('force');

    // H1: a manual order discount over 100 % or over the subtotal - its message is shown under the field and stops the save
    // (the server refuses it too). Never with a coupon: the fields then hold the coupon's terms.
    const orderDiscountMessage = orderDiscountError({
        discountType: data.discount_type,
        discountValue: data.discount_value,
        couponCode: data.coupon_code,
        subtotal: totals.rawSubtotal,
    });

    // ---- Coupon validation ----
    const canCheckCoupon = !!data.coupon_code && !!data.customer_id && !showNewCustomer && subtotal > 0;
    // L4: the Apply success message only while its amount still applies, and never next to a newer coupon error
    const couponSuccess = couponSuccessMessage(couponState, {
        rawSubtotal: subtotal,
        hasCouponError: !!pageErrors.coupon_code && pageErrors !== couponState.errorsAtApply,
    });
    // Offers Phase 3: Apply sends the subtotal after the item offers and special prices - so it first waits for the offers check
    // of the form as it is (a failed check doesn't hold it up: the save stays blocked until the offers are checked anyway)
    const [couponWaitsForOffers, setCouponWaitsForOffers] = useState(false);
    const handleCheckCoupon = () => {
        if (!canCheckCoupon || couponChecking || couponWaitsForOffers || isOrderOwnCoupon) return; // N10 (D6): never for the order's own coupon
        if (offersLive && !offersFresh && !offersFailed) {
            setCouponWaitsForOffers(true);
            offerPreview.checkNow();
            return;
        }
        applyCoupon();
    };
    useEffect(() => {
        if (!couponWaitsForOffers || (!offersFresh && !offersFailed)) return;
        setCouponWaitsForOffers(false);
        applyCoupon();
    }, [couponWaitsForOffers, offersFresh, offersFailed]);
    const applyCoupon = async () => {
        if (!canCheckCoupon || couponChecking || isOrderOwnCoupon) return; // N10 (D6): never for the order's own coupon
        const code = data.coupon_code; // N2: the code this answer is about
        setCouponChecking(true);
        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content
                || decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '');
            const res = await fetch(url('/coupons/validate'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    code,
                    customer_id: data.customer_id,
                    subtotal,
                }),
            });
            const json = await res.json();
            setCouponState({
                status: json.valid ? 'valid' : 'invalid',
                message: json.message || (json.valid ? 'Coupon is valid.' : 'Invalid coupon.'),
                subtotal, // L4: the subtotal this answer is about (its amount no longer applies once that changes)
                errorsAtApply: pageErrors, // L4: a coupon error the server sends after this Apply hides its success message
            });
            if (json.valid) {
                // Override the manual discount with the coupon's so the totals reflect it
                setData((d) => ({
                    ...d,
                    discount_type: json.discount_type,
                    discount_value: json.discount_value,
                }));
                // N2: this coupon is now in charge of the discount (locked; removed again if its code is removed)
                setCouponDiscount({ code: normalizeCode(code), type: json.discount_type, value: json.discount_value });
                setRemovedCouponCode(null);
                offerPreview.checkNow(); // Offers Phase 3: a coupon applied is checked at once
            }
        } catch (err) {
            setCouponState({ status: 'invalid', message: 'Could not verify coupon — try again.' });
        } finally {
            setCouponChecking(false);
        }
    };

    // ---- Submit ----
    // Offers Phase 3, the save gate: a save goes with the offers the form shows, checked for the form as it is (or, nothing changed
    // since the page opened, the edit page's fingerprint of the saved offers). Not checked yet: the save waits for the check; the
    // check changed the grand total meanwhile: not saved, a notice asks to check it; the check failed: blocked until Retry works.
    const [offersGateNotice, setOffersGateNotice] = useState(null);
    const [offersGateBlocked, setOffersGateBlocked] = useState(false);
    const [saveWaitsForOffers, setSaveWaitsForOffers] = useState(null); // { shownTotal } while a save waits for the check
    const approvedOffersFingerprint = useRef(null); // the fingerprint of the offers the save goes with
    useEffect(() => {
        if (!offersBlocked) setOffersGateBlocked(false); // the check worked again: the blocked save's box goes (Save is clicked again)
    }, [offersBlocked]);

    const handleSubmit = (e) => {
        e.preventDefault();
        setOffersGateNotice(null);

        // L4: a typed coupon code that was never applied would be applied by the server without the totals showing it
        if (couponPending) {
            setCouponPendingBlocked(true);
            couponInputRef.current?.focus();
            return;
        }

        // H1: a manual order discount over its limit is not sent - the message is already under the field
        if (orderDiscountMessage) {
            discountInputRef.current?.focus();
            return;
        }

        if (offersLive) {
            const gate = submitGate({ fresh: offersFresh, failed: offersBlocked, shownTotal: totals.grandTotal, total: totals.grandTotal });
            if (gate === 'failed') {
                setOffersGateBlocked(true);
                return;
            }
            if (gate === 'wait') {
                setSaveWaitsForOffers({ shownTotal: totals.grandTotal });
                offerPreview.checkNow();
                return;
            }
            approvedOffersFingerprint.current = offersFingerprintNow;
        }

        continueSave();
    };

    const continueSave = () => {
        // M5: an edit that changes the order's status is confirmed first (the box lists what the change will do)
        if (isEdit && data.status !== order.status) {
            setStatusConfirmOpen(true);
            return;
        }

        submitOrder();
    };

    // Offers Phase 3: a save that waited for the offers check goes on once the check of the form as it is has answered
    useEffect(() => {
        if (!saveWaitsForOffers) return;
        const gate = submitGate({ fresh: offersFresh, failed: offersBlocked, shownTotal: saveWaitsForOffers.shownTotal, total: totals.grandTotal });
        if (gate === 'wait') return;
        setSaveWaitsForOffers(null);
        if (gate === 'failed') {
            setOffersGateBlocked(true);
            return;
        }
        if (gate === 'changed') {
            setOffersGateNotice(totalChangedNotice(formatCurrency(totals.grandTotal)));
            return;
        }
        approvedOffersFingerprint.current = offersFingerprintNow;
        continueSave();
    }, [saveWaitsForOffers, offersFresh, offersBlocked, totals.grandTotal]);

    const confirmStatusAndSubmit = () => {
        setStatusConfirmOpen(false);
        submitOrder();
    };

    const sumQty = (lines) => (lines ?? []).reduce((sum, line) => sum + (Number(line.qty) || 0), 0);
    const statusConfirmation = isEdit && data.status !== order.status ? statusChangeConfirmation({
        orderNumber: order.order_number,
        from: order.status,
        to: data.status,
        itemCount: sumQty(data.items),        // what a delivery would take: the lines being saved
        takenCount: sumQty(order.items),      // what a delivered order took: its saved lines
        couponCode: data.status === 'cancelled' ? (order.coupon_code ?? '') : (data.coupon_code ?? ''),
        paymentStatus: data.payment_status,
    }) : null;
    // keeps the box's text while it fades out after Confirm / Cancel
    const lastStatusConfirmation = useRef(null);
    if (statusConfirmation) lastStatusConfirmation.current = { ...statusConfirmation, to: data.status };
    const shownStatusConfirmation = lastStatusConfirmation.current;

    const submitOrder = () => {
        // Clean items: strip _key, ensure proper types for backend (N1: the same cleaning, now shared with the totals preview)
        // Offers Phase 3: plus reward: true on a reward line while offers are live (else exactly as before)
        const cleanedItems = submittedItems(data.items, offersLive);

        const payload = {
            customer_id: showNewCustomer ? null : data.customer_id,
            sales_user_id: data.sales_user_id,
            new_customer: showNewCustomer ? data.new_customer : undefined,
            order_date: data.order_date,
            items: cleanedItems,
            discount_type: data.discount_value > 0 ? data.discount_type : null,
            discount_value: parseFloat(data.discount_value) || 0,
            shipping_cost: parseFloat(data.shipping_cost) || 0,
            payment_method: data.payment_method,
            payment_status: data.payment_status,
            notes: data.notes || null,
            coupon_code: data.coupon_code || null,
            status: data.status || 'confirmed',
            order_version: isEdit ? data.order_version : undefined, // M3
            // Offers Phase 3: the fingerprint of the offers shown (Q9), the removed offers (C3) and "Re-check offers" - none of them
            // while offers are not live (the payload of before)
            ...offerPayloadFields({ live: offersLive, fingerprint: approvedOffersFingerprint.current ?? offersFingerprintNow,
                removedOfferIds, recheck: recheckOffers }),
        };

        const target = isEdit ? url(`/orders/${order.id}`) : url('/orders');
        const method = isEdit ? 'put' : 'post';

        setSubmitting(true);
        router[method](target, payload, {
            onFinish: () => setSubmitting(false),
        });
    };

    // ---- Custom "No options" message with Add button ----
    const CustomerNoOptionsMessage = ({ inputValue }) => (
        <div className="py-2 px-3 text-center">
            <p className="text-sm text-gray-500 mb-2">
                No customer found{inputValue ? ` for "${inputValue}"` : ''}
            </p>
            <button
                type="button"
                onMouseDown={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    startNewCustomer(inputValue);
                }}
                className="inline-flex items-center gap-1.5 rounded-lg bg-primary-500 px-3 py-1.5 text-sm font-medium text-white hover:bg-primary-600 transition"
            >
                <UserPlus className="h-3.5 w-3.5" />
                Add New Customer
            </button>
        </div>
    );

    return (
        <VendorLayout title={isEdit ? 'Edit Order' : 'New Order'}>
            <Head title={isEdit ? 'Edit Order' : 'New Order'} />

            <form onSubmit={handleSubmit} className="space-y-6 max-w-6xl">

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-3 lg:items-start">

                {/* ── Left column: Steps 1 & 2 ── */}
                <div className="space-y-6 lg:col-span-2">

                {/* ── Step 1: Customer ── */}
                <Card>
                    <CardHeader
                        title="Step 1 · Customer"
                        subtitle={`Order ${nextOrderNumber || ''}`}
                    />

                    {!showNewCustomer ? (
                        <div className="space-y-3">
                            <div>
                                <Label required>Customer</Label>
                                <SearchableSelect
                                    options={customerOptions}
                                    value={customerOptions.find((o) => o.value === data.customer_id) || null}
                                    onChange={(opt) => {
                                        setData('customer_id', opt?.value || null);
                                        if (opt?.value) {
                                            // Jump straight to the scan input so vendor can start scanning immediately
                                            setTimeout(() => { try { scanInputRef.current?.focus(); } catch {} }, 50);
                                        }
                                    }}
                                    placeholder="Search by name or WhatsApp number..."
                                    error={customerStepError(allErrors, { showNewCustomer, customerId: data.customer_id }) /* H3 */}
                                    filterOption={filterCustomers}
                                    noOptionsMessage={CustomerNoOptionsMessage}
                                    onInputChange={(val) => setCustomerSearch(val)}
                                />
                            </div>
                            <button
                                type="button"
                                onClick={() => startNewCustomer(customerSearch)}
                                className="inline-flex items-center gap-1.5 text-sm font-medium text-primary-600 hover:text-primary-700 transition"
                            >
                                <UserPlus className="h-4 w-4" />
                                Add New Customer
                            </button>
                        </div>
                    ) : (
                        <div className="rounded-lg border border-dashed border-primary-300 bg-primary-50/40 p-4">
                            <div className="flex items-center justify-between mb-4">
                                <p className="text-sm font-semibold text-primary-700 flex items-center gap-2">
                                    <UserPlus className="h-4 w-4" />
                                    New Customer (quick-add)
                                </p>
                                <button
                                    type="button"
                                    onClick={cancelNewCustomer}
                                    className="rounded-lg p-1 text-gray-400 hover:bg-gray-200 hover:text-gray-600 transition"
                                    title="Cancel"
                                >
                                    <X className="h-4 w-4" />
                                </button>
                            </div>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <Label required>Name</Label>
                                    <TextInput
                                        value={data.new_customer.name}
                                        onChange={(e) => setData('new_customer', { ...data.new_customer, name: e.target.value })}
                                        placeholder="Customer name"
                                        error={allErrors['new_customer.name']}
                                        autoFocus
                                    />
                                </div>
                                <div>
                                    <Label required>WhatsApp Number</Label>
                                    <PhoneInput
                                        dial={newPhone.dial}
                                        number={newPhone.national}
                                        onChange={handleNewPhoneChange}
                                        error={allErrors['new_customer.whatsapp']}
                                    />
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={cancelNewCustomer}
                                className="mt-3 text-sm text-gray-500 hover:text-gray-700 underline"
                            >
                                Cancel — pick existing customer instead
                            </button>
                        </div>
                    )}
                </Card>

                {/* ── Step 2: Line Items ── */}
                <Card>
                    <CardHeader
                        title="Step 2 · Products"
                        subtitle="Add products to this order"
                    />

                    {/* Barcode scan bar */}
                    <div className="mb-4 rounded-lg border border-blue-200 bg-blue-50/40 p-3">
                        <div className="flex items-center gap-2">
                            <input
                                ref={scanInputRef}
                                type="text"
                                value={scanInput}
                                onChange={(e) => setScanInput(e.target.value)}
                                onKeyDown={onScanKeyDown}
                                placeholder="Scan or type barcode / SKU and press Enter"
                                autoFocus
                                className="flex-1 rounded-lg border border-blue-300 bg-white px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500 outline-none"
                            />
                            <button
                                type="button"
                                onClick={() => setScannerOpen(true)}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-3 py-2 text-sm font-medium text-white hover:bg-blue-700 transition"
                                title="Open camera scanner (mobile/tablet)"
                            >
                                <Camera className="h-4 w-4" /> Camera
                            </button>
                        </div>
                        {scanLooking && <p className="mt-2 text-xs text-gray-500">Looking up…</p>}
                        {scanFeedback?.type === 'success' && (
                            <p className="mt-2 text-xs font-medium text-emerald-700">✓ {scanFeedback.text}</p>
                        )}
                        {scanFeedback?.type === 'error' && (
                            <p className="mt-2 text-xs font-medium text-red-600">✗ {scanFeedback.text}</p>
                        )}
                        <p className="mt-1.5 text-[11px] text-gray-500">USB scanner: just scan — it'll type the code and submit automatically. Tablet: tap Camera.</p>
                    </div>

                    <OrderOffersContext.Provider value={offerRowsContext /* Offers Phase 3: each row's offer */}>
                    <div className="space-y-2">
                        {data.items.map((item, idx) => (
                            <ItemRow
                                key={item._key}
                                item={item}
                                idx={idx}
                                products={products}
                                productOptions={productOptions}
                                allItems={data.items}
                                allErrors={allErrors}
                                updateItem={updateItem}
                                removeItem={removeItem}
                                handleProductChange={handleProductChange}
                                handleVariantChange={handleVariantChange}
                                isEdit={isEdit}
                                order={order}
                                canRemove={data.items.length > 1}
                                limits={limits}
                                reservedStock={reservedStock ?? {}}
                                needsStock={data.status !== 'cancelled'}
                            />
                        ))}
                    </div>
                    </OrderOffersContext.Provider>

                    <button
                        type="button"
                        onClick={addItem}
                        className="mt-4 inline-flex items-center gap-2 rounded-lg border border-dashed border-primary-300 px-4 py-2.5 text-sm font-medium text-primary-600 hover:bg-primary-50 transition w-full justify-center"
                    >
                        <Plus className="h-4 w-4" />
                        Add Another Product
                    </button>

                    {/* Offers Phase 3: the order's offers (only while offers are live) */}
                    {offersModel && (
                        <OffersPanel
                            model={offersModel}
                            format={formatCurrency}
                            loading={offerPreview.loading}
                            checked={!!shownOffers}
                            offersError={allErrors.offers ?? null}
                            previewError={offersFailed ? offersAnswer.kind : null}
                            onRemove={removeOffer}
                            onRestore={restoreOffer}
                            onAddReward={addRewardRow}
                            onRecheck={() => setRecheckOffers(true)}
                            onUndoRecheck={() => setRecheckOffers(false)}
                            onRetry={retryOffers}
                        />
                    )}
                </Card>

                </div>{/* /left column */}

                {/* ── Right column: Step 3 (sticky) ── */}
                <div className="lg:col-span-1 lg:sticky lg:top-24">

                {/* ── Step 3: Order Summary ── */}
                <Card>
                    <CardHeader
                        title="Step 3 · Summary & Payment"
                        subtitle="Apply discounts and set payment details"
                    />

                    <div className="space-y-6">
                        <div className="space-y-4">
                            {/* Order date */}
                            <div>
                                <Label required>Order Date</Label>
                                <TextInput
                                    type="date"
                                    value={data.order_date}
                                    onChange={(e) => setData('order_date', e.target.value)}
                                    error={allErrors.order_date}
                                />
                            </div>

                            {/* Salesperson */}
                            <div>
                                <Label required>Salesperson</Label>
                                <select
                                    value={data.sales_user_id}
                                    onChange={(e) => setData('sales_user_id', e.target.value ? Number(e.target.value) : '')}
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                                >
                                    <option value="">— Select salesperson —</option>
                                    {salesPeople.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.name}{p.is_owner ? ' (Owner)' : ''}
                                        </option>
                                    ))}
                                </select>
                                {allErrors.sales_user_id && (
                                    <p className="mt-1 text-sm text-red-500">{allErrors.sales_user_id}</p>
                                )}
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <Label>Order Discount</Label>
                                    <select
                                        value={data.discount_type}
                                        onChange={(e) => setData('discount_type', e.target.value)}
                                        disabled={discountLocked /* N2 */}
                                        className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition disabled:bg-gray-100 disabled:text-gray-500 disabled:cursor-not-allowed"
                                    >
                                        <option value="flat">Flat (₹)</option>
                                        <option value="percent">Percent (%)</option>
                                    </select>
                                </div>
                                <div>
                                    <Label>Discount Value</Label>
                                    <TextInput
                                        ref={discountInputRef}
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        value={data.discount_value}
                                        onChange={(e) => setData('discount_value', e.target.value)}
                                        disabled={discountLocked /* N2 */}
                                        className="disabled:bg-gray-100 disabled:text-gray-500 disabled:cursor-not-allowed"
                                        data-order-discount-input
                                        error={orderDiscountMessage || allErrors.discount_value /* H1: the form's check, else the server's */}
                                    />
                                </div>
                                {discountLocked && (
                                    <p data-coupon-lock className="col-span-2 -mt-1 text-xs text-gray-500">
                                        Set by coupon {activeCoupon.code}. Remove the coupon code to enter a manual discount.
                                    </p>
                                )}
                                {offerDiscountNote && (
                                    <p data-offer-discount-note className="col-span-2 -mt-1 text-xs text-emerald-700">
                                        {offerDiscountNote /* Offers Phase 3 (D3): one order discount - a coupon / manual one, or an offer's */}
                                    </p>
                                )}
                            </div>

                            <div>
                                <Label>Shipping Cost (₹)</Label>
                                <TextInput
                                    type="number"
                                    min="0"
                                    max={limits.shipping_max /* L3: the server's shipping limit */}
                                    step="0.01"
                                    value={data.shipping_cost}
                                    onChange={(e) => setData('shipping_cost', e.target.value)}
                                    placeholder="0.00"
                                    error={allErrors.shipping_cost}
                                />
                                <p className="mt-1 text-xs text-gray-400">Added to the grand total.</p>
                            </div>

                            <div className="grid grid-cols-1 gap-3">
                                <div>
                                    <Label>Order Status</Label>
                                    <select
                                        value={data.status}
                                        onChange={(e) => setData('status', e.target.value)}
                                        className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                                    >
                                        {/* M5: on an edit, statuses the saved order can't change to are greyed out (not hidden); a new order: all */}
                                        {statusOptions(isEdit ? allowedStatuses : null).map((option) => (
                                            <option key={option.value} value={option.value} disabled={option.disabled}>{option.label}</option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <Label>Payment Method</Label>
                                    <select
                                        value={data.payment_method}
                                        onChange={(e) => setData('payment_method', e.target.value)}
                                        className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                                    >
                                        <option value="cash">Cash</option>
                                        <option value="upi">UPI</option>
                                        <option value="bank_transfer">Bank Transfer</option>
                                        <option value="card">Card</option>
                                    </select>
                                </div>
                                <div>
                                    <Label>Payment Status</Label>
                                    <select
                                        value={data.payment_status}
                                        onChange={(e) => setData('payment_status', e.target.value)}
                                        className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                                    >
                                        <option value="paid">Paid</option>
                                        <option value="pending">Pending</option>
                                        <option value="partial">Partial</option>
                                    </select>
                                </div>
                            </div>

                            <div>
                                <Label>Coupon Code</Label>
                                <div className="flex gap-2">
                                    <div className="flex-1">
                                        <TextInput
                                            ref={couponInputRef}
                                            value={data.coupon_code}
                                            onKeyDown={(e) => {
                                                // L4: Enter applies the coupon (like the scan field's Enter) - never submits the order
                                                if (e.key === 'Enter') {
                                                    e.preventDefault();
                                                    handleCheckCoupon();
                                                }
                                            }}
                                            onChange={(e) => {
                                                setCouponPendingBlocked(false); // L4
                                                // N2: the coupon's discount goes with its code - removed when the code is cleared
                                                // or changed, restored when the same code is typed again
                                                // N10 (D6): the order's own coupon comes back on its saved terms
                                                const code = e.target.value.toUpperCase();
                                                const was = activeCouponFor(data.coupon_code, couponDiscount, originalCoupon);
                                                const now = activeCouponFor(code, couponDiscount, originalCoupon);
                                                if (was && !now) setRemovedCouponCode(was.code); else if (now) setRemovedCouponCode(null);
                                                setData((d) => ({ ...d, coupon_code: code, ...(discountForCouponCode(code, d.coupon_code, couponDiscount, originalCoupon) || {}) }));
                                            }}
                                            placeholder="Optional coupon code"
                                            error={allErrors.coupon_code}
                                        />
                                    </div>
                                    <button
                                        type="button"
                                        onClick={handleCheckCoupon}
                                        disabled={!canCheckCoupon || couponChecking || couponWaitsForOffers || isOrderOwnCoupon /* N10 (D6) */}
                                        className="rounded-lg border border-primary-500 bg-primary-50 px-3 py-2 text-sm font-medium text-primary-700 hover:bg-primary-100 transition disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap"
                                    >
                                        {couponChecking || couponWaitsForOffers ? 'Checking…' : 'Apply'}
                                    </button>
                                </div>
                                {!canCheckCoupon && data.coupon_code && (
                                    <p className="mt-1 text-xs text-gray-400">
                                        {showNewCustomer ? 'Coupons require an existing customer.' :
                                         !data.customer_id ? 'Pick a customer first to verify the coupon.' :
                                         subtotal === 0 ? 'Add at least one item to verify.' : ''}
                                    </p>
                                )}
                                {couponPending && (
                                    <p data-coupon-pending className={`mt-1 text-xs ${couponPendingBlocked ? 'text-red-600 font-medium' : 'text-amber-700'}`}>
                                        Click Apply to use this coupon, or clear the code.
                                    </p>
                                )}
                                {couponSuccess && (
                                    <p className="mt-1 text-xs text-emerald-600 font-medium">✓ {couponSuccess}</p>
                                )}
                                {couponState.status === 'invalid' && (
                                    <p className="mt-1 text-xs text-red-600">✗ {couponState.message}</p>
                                )}
                                {isOrderOwnCoupon && (
                                    <p data-coupon-original className="mt-1 text-xs text-gray-500">
                                        This order's own coupon: it stays on the terms it was redeemed with.
                                    </p>
                                )}
                                {removedCouponCode && !discountLocked && (
                                    <p data-coupon-removed className="mt-1 text-xs text-amber-700">
                                        Coupon {removedCouponCode} removed: its discount was removed too. You can enter a manual discount.
                                    </p>
                                )}
                            </div>

                            <div>
                                <Label>Notes</Label>
                                <textarea
                                    value={data.notes}
                                    onChange={(e) => setData('notes', e.target.value)}
                                    maxLength={limits.notes_max /* L3: the server's notes limit (characters) */}
                                    rows={3}
                                    placeholder="Internal notes (not shown on invoice)..."
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                                />
                            </div>
                        </div>

                        {/* Right — totals */}
                        <div>
                            <div className="rounded-xl border border-gray-200 bg-gray-50 p-5 space-y-3">
                                <h3 className="text-sm font-semibold text-gray-700 mb-4">Order Total</h3>

                                <div className="flex justify-between text-sm text-gray-600">
                                    <span>Subtotal ({data.items.length} item{data.items.length !== 1 ? 's' : ''})</span>
                                    <span className="font-medium text-gray-900">{formatCurrency(totals.subtotal)}</span>
                                </div>
                                {totals.offerLineDiscount > 0 && (
                                    <p data-offer-line-note className="-mt-2 text-xs text-emerald-700">
                                        After {formatCurrency(totals.offerLineDiscount)} item offers and special prices
                                    </p>
                                )}

                                {Number(data.discount_value) > 0 && (
                                    <div className="flex justify-between text-sm text-gray-600">
                                        <span>
                                            Discount
                                            {data.discount_type === 'percent' ? ` (${data.discount_value}%)` : ''}
                                        </span>
                                        <span className="font-medium text-red-600">
                                            - {data.discount_type === 'flat'
                                                ? formatCurrency(data.discount_value)
                                                : formatCurrency(totals.discount) /* N1: rounded like the saved discount */}
                                        </span>
                                    </div>
                                )}

                                {totals.offerDiscount > 0 && (
                                    <div data-offer-total className="flex justify-between text-sm text-gray-600">
                                        <span>Offer: {shownOffers?.order_offer?.name ?? ''}</span>
                                        <span className="font-medium text-emerald-600">−{formatCurrency(totals.offerDiscount)}</span>
                                    </div>
                                )}

                                {totals.taxTotal > 0 && (
                                    <div className="flex justify-between text-sm text-gray-600">
                                        <span>GST {pricesIncludeTax ? '(included)' : ''}</span>
                                        <span className="font-medium text-gray-900">{pricesIncludeTax ? '' : '+ '}{formatCurrency(totals.taxTotal)}</span>
                                    </div>
                                )}

                                {totals.shipping > 0 && (
                                    <div className="flex justify-between text-sm text-gray-600">
                                        <span>Shipping</span>
                                        <span className="font-medium text-gray-900">+ {formatCurrency(totals.shipping)}</span>
                                    </div>
                                )}

                                <div className="border-t border-gray-200 pt-3 flex justify-between">
                                    <span className="font-semibold text-gray-900">Grand Total</span>
                                    <span className="text-lg font-bold text-primary-700">{formatCurrency(totals.grandTotal)}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </Card>

                </div>{/* /right column */}

                </div>{/* /grid */}

                {/* H3: any server error the form doesn't show next to a field, so a refused save is never silent */}
                {otherErrors.length > 0 && (
                    <div data-unhandled-errors className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                        <p className="font-medium">Please fix the following before saving:</p>
                        <ul className="mt-1 list-disc space-y-0.5 pl-5">
                            {otherErrors.map((m) => <li key={m}>{m}</li>)}
                        </ul>
                    </div>
                )}

                {/* Offers Phase 3: the save gate - the offers changed the total while the save waited for them, or they couldn't be checked */}
                {offersGateNotice && (
                    <div data-offers-gate-notice className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800">
                        {offersGateNotice}
                    </div>
                )}
                {offersGateBlocked && offersBlocked && (
                    <div data-offers-gate-failed className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                        <span>The offers couldn't be checked, so the order can't be saved yet.</span>
                        <button type="button" onClick={retryOffers}
                            className="rounded border border-red-300 bg-white px-3 py-1 text-sm font-medium text-red-700 hover:bg-red-100">
                            Retry
                        </button>
                    </div>
                )}

                {/* ── Actions ── */}
                <div className="flex items-center justify-end gap-3">
                    <Link
                        href={url('/orders')}
                        className="inline-flex items-center rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50 transition"
                    >
                        Cancel
                    </Link>
                    <Button type="submit" loading={submitting || !!saveWaitsForOffers} disabled={submitting || !!saveWaitsForOffers}>
                        <ShoppingCart className="h-4 w-4" />
                        {isEdit ? 'Update Order' : 'Create Order'}
                    </Button>
                </div>
            </form>

            <BarcodeScannerModal
                show={scannerOpen}
                onClose={() => setScannerOpen(false)}
                onScan={handleScannedCode}
            />

            {/* ── M5: confirm the change of status on Update (what it will do); nothing is sent until Confirm ── */}
            <Modal show={statusConfirmOpen} onClose={() => setStatusConfirmOpen(false)} title={shownStatusConfirmation?.title ?? ''} maxWidth="md">
                <div className="space-y-4 pt-1">
                    <ul className="list-disc space-y-1.5 pl-5 text-sm text-gray-700">
                        {(shownStatusConfirmation?.effects ?? []).map((effect) => <li key={effect}>{effect}</li>)}
                    </ul>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" onClick={() => setStatusConfirmOpen(false)}>{shownStatusConfirmation?.cancelLabel}</Button>
                        <Button type="button" variant={shownStatusConfirmation?.to === 'cancelled' ? 'danger' : 'primary'} onClick={confirmStatusAndSubmit}
                            disabled={!statusConfirmOpen}>
                            {shownStatusConfirmation?.confirmLabel}
                        </Button>
                    </div>
                </div>
            </Modal>
        </VendorLayout>
    );
}
