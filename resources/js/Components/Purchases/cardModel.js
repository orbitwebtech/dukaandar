// Purchase card state <-> server payload (see PurchaseService for the payload contract).
import { lineTotals, sumTotals } from '@/lib/purchase';

let seq = 0;
const nextKey = () => `card-${Date.now()}-${++seq}`;

const productDefaults = () => ({
    category_id: '',
    sku: '',
    barcode: '',
    selling_price: '',
    attributes: [{ name: '', values: [] }],
    variants: [],
    apply: { cost: '', selling_price: '', qty: '' },
    // productType 'existing' (Phase 6a): the picked product + whether to update its cost price
    existing: null,
    update_cost_price: true,
    // existing VARIABLE product (Phase 6b): one row per existing variant
    existingRows: [],
    // "Create as a separate product" confirmed for this (trimmed, lower-case) name; '' = not confirmed
    allowDuplicateFor: '',
});

export const nameKey = (name) => String(name || '').trim().toLowerCase();

/** True when the user confirmed a separate product for the card's CURRENT name (editing the name resets it). */
export const duplicateConfirmed = (card) => !!card.allowDuplicateFor && card.allowDuplicateFor === nameKey(card.name);

/** Grid rows for an existing variable product picked in the search (Phase 6b). Blank qty = skipped. */
export function existingRowsFor(product) {
    return (product?.variants || []).map((v) => ({
        variant_id: v.id,
        label: v.label,
        attributes: v.attributes,
        sku: v.sku,
        barcode: v.barcode,
        stock_qty: v.stock_qty,
        cost_price: v.cost_price,
        current_selling_price: v.selling_price,
        matched: v.id === product.matched_variant_id,
        qty: '',
        cost: v.cost_price ?? '',
        update_cost_price: true,
        selling_price: '',
    }));
}

const comboKey = (attrs) => JSON.stringify(
    Object.entries(attrs || {}).map(([k, v]) => [String(k).trim().toLowerCase(), String(v).trim().toLowerCase()]).sort(),
);

/**
 * "Use Existing Product Instead" (Phase 6c): the patch that turns a NEW product card into an
 * existing-product card for `product` (as returned by the picker endpoints).
 * Kept: GST (it's from the supplier's bill); for a simple target the qty and the cost typed;
 * for a variable target the qty / cost of new-variant rows whose attributes exactly match an
 * existing variant. Never carried over: SKU, barcode and the new product's selling price (for an
 * existing product a selling price would be a price CHANGE, which the user must choose explicitly).
 */
export function switchToExisting(card, product) {
    const patch = {
        productType: 'existing',
        existing: product,
        name: product.name,
        selling_price: '',
        update_cost_price: true,
        sku: '',
        barcode: '',
        existingRows: [],
        allowDuplicateFor: '',
        _dupMatches: [],
        _dupFor: '',
    };

    if (product.type === 'variable') {
        const rows = existingRowsFor(product);
        if (card.productType === 'variable') {
            const typed = new Map((card.variants || []).filter((v) => Number(v.qty) > 0).map((v) => [comboKey(v.attributes), v]));
            rows.forEach((r) => {
                const t = typed.get(comboKey(r.attributes));
                if (t) {
                    r.qty = String(t.qty);
                    if (t.cost !== '' && t.cost != null) r.cost = t.cost;
                }
            });
        }
        patch.existingRows = rows;
    } else if (card.productType === 'variable' || card.cost === '' || card.cost == null) {
        // A new-variable card has no single cost of its own; start from the product's current cost.
        patch.cost = product.cost_price ?? '';
    }

    return patch;
}

export const isExistingVariable = (card) => card.saved !== 'product' && card.addToProduct && card.productType === 'existing' && card.existing?.type === 'variable';

/** A brand-new, unsaved card (starts as an expense line). */
export function newCard() {
    return {
        _key: nextKey(),
        id: null,
        saved: null, // null | 'expense' | 'product'
        addToProduct: false,
        productType: 'simple',
        name: '',
        qty: '', // starts empty: optional on an expense line; a product line must have one typed in (nothing is filled in automatically)
        cost: '',
        gst_percent: 0,
        ...productDefaults(),
    };
}

/** Card from the server's `cards` prop (edit page). */
export function cardFromServer(c) {
    const first = c.lines?.[0] || {};

    if (c.mode === 'saved_product') {
        return {
            _key: nextKey(),
            id: c.id,
            saved: 'product',
            item_type: c.item_type,
            name: c.name,
            product: c.product,
            product_deleted: c.product_deleted,
            product_archived: c.product_archived, // P3: shown as "Archived product" (it still exists)
            gst_percent: c.gst_percent,
            qty: first.qty,
            cost: first.cost,
            lines: (c.lines || []).map((l) => ({ ...l })),
        };
    }

    const original = { name: c.name, qty: first.qty, cost: first.cost, gst_percent: c.gst_percent };
    return {
        _key: nextKey(),
        id: c.id,
        saved: 'expense',
        addToProduct: false,
        productType: 'simple',
        ...original,
        original,
        ...productDefaults(),
    };
}

export const isVariableSavedProduct = (card) => card.saved === 'product' && ['new_variable', 'existing_variable'].includes(card.item_type);
export const isNewProduct = (card) => card.saved !== 'product' && card.addToProduct && card.productType !== 'existing';
export const isExistingProduct = (card) => card.saved !== 'product' && card.addToProduct && card.productType === 'existing';
/** An expense line: "Add this to a Product?" unticked (a new card, or a saved expense line not being converted). Its Qty is optional. */
export const isExpenseCard = (card) => card.saved !== 'product' && !card.addToProduct;

const isBlank = (v) => v === null || v === undefined || String(v).trim() === '';

/**
 * The quantity the card's single line is calculated with, as on the server: null for an expense line left without a
 * quantity (its cost is then the line amount); a product line without a quantity counts as 0 (the server requires one).
 */
export const cardQty = (card) => (isBlank(card.qty) ? (isExpenseCard(card) ? null : 0) : card.qty);

/** Preview totals for one card (server recalculates on save). */
export function cardTotals(card) {
    const gst = card.gst_percent;
    if (card.saved === 'product') {
        const lines = isVariableSavedProduct(card) ? card.lines : [{ qty: card.qty, cost: card.cost }];
        return sumTotals(lines.map((l) => lineTotals(l.qty, l.cost, gst)));
    }
    if (card.addToProduct && card.productType === 'variable') {
        return sumTotals(card.variants.filter((v) => Number(v.qty) > 0).map((v) => lineTotals(v.qty, v.cost, gst)));
    }
    if (isExistingVariable(card)) {
        return sumTotals(card.existingRows.filter((r) => Number(r.qty) > 0).map((r) => lineTotals(r.qty, r.cost, gst)));
    }
    return lineTotals(cardQty(card), card.cost, gst);
}

const blankToNull = (v) => (v === '' || v === undefined ? null : v);

/** Card -> payload item for POST/PUT /purchases. */
export function toPayload(card) {
    if (card.saved === 'product') {
        return isVariableSavedProduct(card)
            ? { mode: 'saved_product', gst_percent: card.gst_percent, lines: card.lines.map((l) => ({ id: l.id, qty: l.qty, cost: l.cost })) }
            : { mode: 'saved_product', id: card.id, qty: card.qty, cost: card.cost, gst_percent: card.gst_percent };
    }

    const base = card.id ? { id: card.id } : {};

    if (!card.addToProduct) {
        // an empty Qty is sent as null: the line is saved without a quantity
        return { ...base, mode: 'expense', name: card.name, qty: isBlank(card.qty) ? null : card.qty, cost: card.cost, gst_percent: card.gst_percent };
    }

    if (card.productType === 'existing' && card.existing?.type === 'variable') {
        // Every row is sent in grid order (the server skips blank / zero qty), so error keys match rows.
        return {
            mode: 'existing_variable',
            product_id: card.existing.id,
            gst_percent: card.gst_percent,
            variants: card.existingRows.map((r) => ({
                variant_id: r.variant_id,
                qty: blankToNull(r.qty),
                cost: blankToNull(r.cost),
                update_cost_price: !!r.update_cost_price,
                selling_price: blankToNull(r.selling_price),
            })),
        };
    }

    if (card.productType === 'existing') {
        // Only brand-new cards can pick an existing product, so no id is sent.
        return {
            mode: 'existing_simple',
            product_id: card.existing?.id ?? null,
            qty: card.qty,
            cost: card.cost,
            gst_percent: card.gst_percent,
            update_cost_price: !!card.update_cost_price,
            selling_price: blankToNull(card.selling_price),
        };
    }

    if (card.productType === 'simple') {
        return {
            ...base,
            mode: 'new_simple',
            name: card.name,
            allow_duplicate_name: duplicateConfirmed(card),
            category_id: blankToNull(card.category_id),
            sku: card.sku,
            barcode: card.barcode,
            selling_price: blankToNull(card.selling_price),
            qty: card.qty,
            cost: card.cost,
            gst_percent: card.gst_percent,
        };
    }

    return {
        ...base,
        mode: 'new_variable',
        name: card.name,
        allow_duplicate_name: duplicateConfirmed(card),
        category_id: blankToNull(card.category_id),
        gst_percent: card.gst_percent,
        attributes: card.attributes.map((a) => ({ name: a.name, values: a.values })),
        variants: card.variants.map((v) => ({
            attributes: v.attributes,
            sku: v.sku,
            barcode: v.barcode,
            cost: blankToNull(v.cost),
            selling_price: blankToNull(v.selling_price),
            qty: blankToNull(v.qty),
        })),
    };
}
