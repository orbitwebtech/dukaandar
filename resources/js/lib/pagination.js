// The shared pagination bar's logic (Components/Pagination.jsx renders it), for a Laravel length-aware paginator:
//  - visible when there is more than one page, or when the page asked for is past the end (e.g. its last row was suspended
//    or deleted): then the Previous / page links lead back - hidden only when everything fits on the one page you are on;
//  - the line "Showing 1–10 of 24 organizations", or "24 organizations" on a page past the end (nothing to count from / to);
//  - the links: page numbers and Previous / Next that have a URL (disabled ones are left out), and Laravel's "..." gaps
//    kept as plain gaps, so far-apart page numbers never run together;
//  - a stable key per link (its label), so the same link keeps its key from page to page and keyboard focus stays on it.

export function paginationView(meta, links = [], label = 'results') {
    if (!meta) return { visible: false, summary: '', items: [] };

    const visible = meta.last_page > 1 || meta.current_page > 1;
    const summary = meta.from
        ? `Showing ${meta.from}–${meta.to} of ${meta.total} ${label}`
        : `${meta.total} ${label}`;
    const items = (links ?? []).flatMap((l, i) => {
        if (l.url) return [{ type: 'link', key: `link:${l.label}`, label: l.label, url: l.url, active: !!l.active }];
        if (l.label === '...') return [{ type: 'gap', key: `gap:${i}` }];
        return []; // a disabled Previous / Next
    });

    return { visible, summary, items };
}
