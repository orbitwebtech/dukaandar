// Product CSV export (P6). Pure functions: no React, no Inertia - unit-tested with node --test.

/** Filters of the Products list that the export carries (the same ones ProductController::index applies). */
export const EXPORT_FILTERS = ['search', 'status', 'category_id'];

/**
 * The export URL for the list view: its filters, values trimmed, blank ones left out. The Products page passes the
 * server's applied filters with the search box's current text (`{ ...filters, search }`), so an export clicked right
 * after typing - before Enter or blur - uses the typed search. status=archived is the Archived view.
 * `base` is the store-scoped path, e.g. url('/products/export').
 */
export function exportHref(base, filters = {}) {
    const params = new URLSearchParams();
    for (const key of EXPORT_FILTERS) {
        const value = filters?.[key];
        if (value === undefined || value === null) continue;
        const text = String(value).trim();
        if (text !== '') params.set(key, text);
    }
    const query = params.toString();

    return query ? `${base}?${query}` : base;
}
