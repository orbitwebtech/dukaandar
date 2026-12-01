// Server validation errors for product variants are keyed by the variant's POSITION in the
// submitted list: "variants.<index>.<field>" (e.g. "variants.2.price"). These helpers show each
// variant's errors on its own card and keep them on the right card when cards are removed or
// inserted after a failed save (positions shift, so the keys must shift with them).

const VARIANT_KEY = /^variants\.(\d+)\.(.+)$/;

/** Errors of the variant at `index`, keyed by field: { price: '…', 'stock_qty': '…' }. */
export function errorsForVariant(errors, index) {
    const out = {};
    for (const [key, message] of Object.entries(errors || {})) {
        const m = VARIANT_KEY.exec(key);
        if (m && Number(m[1]) === index) out[m[2]] = message;
    }
    return out;
}

/**
 * The same errors with every variant key moved to its new position. `newIndexOf(oldIndex)` returns
 * the new index, or null to drop that variant's errors (it was removed). Other errors are kept as-is.
 */
export function reindexVariantErrors(errors, newIndexOf) {
    const out = {};
    for (const [key, message] of Object.entries(errors || {})) {
        const m = VARIANT_KEY.exec(key);
        if (!m) {
            out[key] = message;
            continue;
        }
        const to = newIndexOf(Number(m[1]));
        if (to !== null && to !== undefined) out[`variants.${to}.${m[2]}`] = message;
    }
    return out;
}

/** Position mapping after removing the variant at `removed`. */
export const afterRemove = (removed) => (i) => (i === removed ? null : i > removed ? i - 1 : i);

/** Position mapping after inserting a new variant at `inserted` (it has no errors yet). */
export const afterInsert = (inserted) => (i) => (i >= inserted ? i + 1 : i);
