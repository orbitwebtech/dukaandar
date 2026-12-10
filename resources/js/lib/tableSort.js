// Customers audit CU-M2: server-side sorting for a paginated table (DataTable's `serverSort`). The server sorts every
// row and sends the active sort back in the page's `filters` (sort + direction); a header click asks for the next sort.

/**
 * The sort a click on column `key` asks for: the column already sorted on flips its direction; another column starts
 * with its first direction ('asc' unless the column says 'desc', e.g. totals where the biggest come first).
 */
export function nextSort(current, key, firstDirection = 'asc') {
    if (current?.sort === key) {
        return { sort: key, direction: current.direction === 'desc' ? 'asc' : 'desc' };
    }
    return { sort: key, direction: firstDirection === 'desc' ? 'desc' : 'asc' };
}

/**
 * The query a header click sends: the page's filters (search, filters, current sort) and its page size, with the new
 * sort, back on page 1.
 */
export function sortQuery(filters, key, firstDirection, perPage) {
    const query = { ...(filters || {}), ...nextSort(filters, key, firstDirection), page: 1 };
    if (perPage) query.per_page = perPage;
    return query;
}

/** The column and direction to show as sorted: the server's when it sorts, else the table's own (client-side) sort. */
export function activeSort(serverSort, filters, localKey, localDirection) {
    if (!serverSort) return { key: localKey, direction: localDirection };
    return filters?.sort ? { key: filters.sort, direction: filters.direction === 'desc' ? 'desc' : 'asc' } : { key: null, direction: 'asc' };
}
