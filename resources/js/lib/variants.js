// Variant helpers for the Purchase form (variable products).
// Mirrors the server rules in PurchaseService: attribute names unique (case-insensitive),
// values trimmed and de-duplicated (case-insensitive, first spelling wins), max 100 combinations.

export const MAX_VARIANTS = 100;
export const MAX_ATTRIBUTES = 5;

export function normalizeValues(values = []) {
    const seen = new Map();
    values.forEach((v) => {
        const value = String(v ?? '').trim();
        if (value && !seen.has(value.toLowerCase())) seen.set(value.toLowerCase(), value);
    });
    return [...seen.values()];
}

/** Attributes with a name and at least one value, cleaned. */
export function cleanAttributes(attributes = []) {
    return attributes
        .map((a) => ({ name: String(a.name ?? '').trim(), values: normalizeValues(a.values) }))
        .filter((a) => a.name && a.values.length);
}

/** Problems that block generating variants, or null when attributes are usable. */
export function attributeProblem(attributes = []) {
    if (!attributes.length) return 'Add at least one attribute.';
    const names = new Set();
    for (const a of attributes) {
        const name = String(a.name ?? '').trim();
        if (!name) return 'Every attribute needs a name.';
        if (names.has(name.toLowerCase())) return `Attribute "${name}" is listed twice.`;
        names.add(name.toLowerCase());
        if (!normalizeValues(a.values).length) return `Add at least one value for "${name}".`;
    }
    const count = combinationCount(attributes);
    if (count > MAX_VARIANTS) return `${count} combinations is too many. The maximum is ${MAX_VARIANTS} variants per product.`;
    return null;
}

export function combinationCount(attributes = []) {
    const clean = cleanAttributes(attributes);
    return clean.length ? clean.reduce((n, a) => n * a.values.length, 1) : 0;
}

/** Cartesian product: [{Color: 'Red', Size: 'S'}, ...] with keys in attribute order. */
export function generateCombinations(attributes = []) {
    return cleanAttributes(attributes).reduce(
        (combos, attr) => combos.flatMap((combo) => attr.values.map((value) => ({ ...combo, [attr.name]: value }))),
        [{}],
    );
}

/** Stable, case-insensitive key for a combination (attribute order preserved). */
export function comboKey(combo = {}) {
    return JSON.stringify(Object.entries(combo).map(([k, v]) => [k.toLowerCase(), String(v).toLowerCase()]));
}

/** "Color: Red, Size: S" */
export function variantLabel(combo = {}) {
    return Object.entries(combo).map(([k, v]) => `${k}: ${v}`).join(', ');
}
